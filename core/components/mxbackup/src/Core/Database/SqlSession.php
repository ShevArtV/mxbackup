<?php

namespace MxBackup\Core\Database;

use MxBackup\Core\Contract\DatabaseAdapterInterface;

/**
 * Предсказуемое соединение на время дампа и импорта: кодировка, режим SQL и
 * часовой пояс не зависят от настроек сайта. Потом всё возвращается как было —
 * соединение общее с MODX.
 */
final class SqlSession
{
    private $database;
    private $saved;

    public function __construct(DatabaseAdapterInterface $database)
    {
        $this->database = $database;
    }

    /** @param array<string, string> $variables Переменные сессии поверх SET NAMES. */
    public function enter(array $variables)
    {
        $rows = $this->database->select(
            'SELECT @@SESSION.sql_mode AS sql_mode, @@SESSION.time_zone AS time_zone,'
            . ' @@SESSION.character_set_client AS character_set_client,'
            . ' @@SESSION.character_set_results AS character_set_results,'
            . ' @@SESSION.collation_connection AS collation_connection,'
            . ' @@SESSION.foreign_key_checks AS foreign_key_checks'
        );
        $this->saved = $rows ? $rows[0] : [];
        $this->database->executeRestoreStatement('SET NAMES utf8mb4');
        $this->apply($variables);
    }

    public function leave()
    {
        $saved = (array) $this->saved;
        $this->saved = null;
        try {
            $this->apply($saved);
        } catch (\Throwable $e) {
            // Соединение оборвано: вместе с ним исчезли и наши настройки.
            return;
        }
    }

    private function apply(array $variables)
    {
        $parts = [];
        foreach ($variables as $name => $value) {
            $parts[] = 'SESSION ' . $name . '=' . (
                $value === null || ctype_digit((string) $value)
                    ? ($value === null ? 'NULL' : $value)
                    : $this->database->quote($value)
            );
        }
        if ($parts) {
            $this->database->executeRestoreStatement('SET ' . implode(', ', $parts));
        }
    }
}
