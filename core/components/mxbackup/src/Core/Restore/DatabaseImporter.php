<?php

namespace MxBackup\Core\Restore;

use MxBackup\Core\Contract\DatabaseAdapterInterface;
use MxBackup\Core\Database\SqlSession;
use MxBackup\Core\Progress\NullProgress;
use MxBackup\Core\Progress\ProgressInterface;
use RuntimeException;

final class DatabaseImporter
{
    private $database;

    public function __construct(DatabaseAdapterInterface $database)
    {
        $this->database = $database;
    }

    /**
     * Прочитать дамп вхолостую: об обрыве или постороннем выражении надо
     * узнать до того, как удалена первая таблица.
     */
    public function check($sqlPath)
    {
        $this->each($sqlPath, function ($sql) {
            $this->assertAllowedStatement($sql);
        });
    }

    /**
     * @param bool $skipDuplicates Обезличенная копия прежних версий могла стереть
     *                             разные значения уникального ключа в одинаковые:
     *                             такие строки пропускаем и называем.
     */
    public function import($sqlPath, ?ProgressInterface $progress = null, $skipDuplicates = false)
    {
        $progress = $progress ?: new NullProgress();
        $progress->advance(0, 'проверка дампа');
        $this->check($sqlPath);

        // Считаем прочитанные байты, а не выражения: сколько всего выражений в
        // дампе, известно только после разбора, а размер файла — сразу.
        $progress->total(filesize((string) $sqlPath) ?: 0);
        $statements = 0;
        $seen = 0;
        $warnings = [];
        $skipped = [];
        $legacy = new LegacyInsert();
        $session = new SqlSession($this->database);
        $session->enter(['sql_mode' => 'NO_AUTO_VALUE_ON_ZERO', 'foreign_key_checks' => '0']);
        try {
            $this->each($sqlPath, function ($sql, $bytes) use (&$statements, &$seen, &$warnings, &$skipped, $legacy, $progress, $skipDuplicates) {
                $legacy->remember($sql);
                try {
                    $this->database->executeRestoreStatement($legacy->convert($sql));
                    $statements++;
                } catch (\Throwable $e) {
                    if ($skipDuplicates && stripos($e->getMessage(), 'Duplicate entry') !== false
                        && preg_match('/^INSERT\s+INTO\s+`((?:[^`]|``)+)`/i', $sql, $match)) {
                        $skipped[$match[1]] = (isset($skipped[$match[1]]) ? $skipped[$match[1]] : 0) + 1;
                        return;
                    }
                    if (!$this->isSchemaObject($sql)) {
                        throw $e;
                    }
                    // Данные уже на месте, а на создание триггеров и процедур у
                    // пользователя базы может не быть прав.
                    $warnings[] = 'Не восстановлен объект базы: ' . $this->excerpt($sql) . ' — ' . $e->getMessage();
                }
                if ($bytes > $seen) {
                    $progress->advance($bytes - $seen, number_format($statements, 0, '.', ' ') . ' выражений');
                    $seen = $bytes;
                }
            });
        } finally {
            $session->leave();
        }
        foreach ($skipped as $table => $rows) {
            $warnings[] = 'Таблица ' . $table . ': пропущено строк с повтором уникального ключа — ' . $rows
                . '. Значения стёрты при обезличивании копии.';
        }
        return ['statements' => $statements, 'bytes' => filesize($sqlPath) ?: 0, 'warnings' => $warnings];
    }

    private function each($path, callable $handler)
    {
        $reader = new SqlStatementReader($path);
        try {
            while (($sql = $reader->next()) !== null) {
                $handler($sql, $reader->getBytes());
            }
        } finally {
            $reader->close();
        }
    }

    private function isSchemaObject($sql)
    {
        return (bool) preg_match('/^(?:DROP|CREATE)\s+(?!TABLE\b)/i', $sql);
    }

    private function assertAllowedStatement($sql)
    {
        $identifier = '`(?:[^`]|``)+`';
        $allowed = [
            '/^SET\s+NAMES\s+utf8mb4$/i',
            '/^SET\s+FOREIGN_KEY_CHECKS\s*=\s*[01]$/i',
            '/^SET\s+SQL_MODE\s*=\s*\'[A-Z0-9_,]*\'$/i',
            '~^SET\s+TIME_ZONE\s*=\s*\'[A-Z0-9_+:/-]+\'$~i',
            '/^DROP\s+(?:TABLE|VIEW|TRIGGER|FUNCTION|PROCEDURE|EVENT)\s+IF\s+EXISTS\s+' . $identifier . '$/i',
            '/^CREATE\s+TABLE\s+' . $identifier . '\s*\(/i',
            '/^CREATE\s+(?:ALGORITHM\s*=\s*\w+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?VIEW\s+' . $identifier . '/i',
            '/^CREATE\s+(?:AGGREGATE\s+)?(?:TRIGGER|FUNCTION|PROCEDURE|EVENT)\s+' . $identifier . '/i',
            '/^INSERT\s+INTO\s+' . $identifier . '\s*\(/i',
        ];
        foreach ($allowed as $pattern) {
            if (preg_match($pattern, $sql)) return;
        }
        throw new RuntimeException('database.sql содержит выражение, которое mxBackup не создаёт: ' . $this->excerpt($sql));
    }

    private function excerpt($sql)
    {
        return substr(preg_replace('/\s+/', ' ', substr($sql, 0, 400)), 0, 80);
    }
}
