<?php

namespace MxBackup\Core\Database;

use MxBackup\Core\Contract\DatabaseAdapterInterface;
use MxBackup\Core\Files\OutputFile;
use MxBackup\Core\Masking\Masker;
use MxBackup\Core\Progress\NullProgress;
use MxBackup\Core\Progress\ProgressInterface;

final class DatabaseDumper
{
    // Без NO_AUTO_VALUE_ON_ZERO строка с id = 0 при вставке получила бы новый номер.
    const HEADER = "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET TIME_ZONE='+00:00';\n\n";

    private $database;
    private $masker;
    private $objects;

    public function __construct(DatabaseAdapterInterface $database, ?Masker $masker = null, ?SchemaObjects $objects = null)
    {
        $this->database = $database;
        $this->masker = $masker;
        $this->objects = $objects;
    }

    public function dump($path, array $tables, $batchSize = 500, ?callable $checkpoint = null, ?ProgressInterface $progress = null)
    {
        $progress = $progress ?: new NullProgress();
        $checkpoint = $checkpoint ?: static function () {
        };
        $report = ['tables' => [], 'rows' => 0, 'objects' => [], 'warnings' => [], 'notices' => []];
        $file = new OutputFile($path);
        $session = new SqlSession($this->database);
        $snapshot = false;
        try {
            $file->write(self::HEADER);
            $this->database->beginConsistentSnapshot();
            $snapshot = true;
            $session->enter(['sql_mode' => '', 'time_zone' => '+00:00']);
            $plain = [];
            foreach ($tables as $table) {
                $checkpoint();
                $progress->advance(0, $table);
                $report['tables'][$table] = $this->dumpTable($file, $table, $batchSize, $checkpoint);
                $report['rows'] += $report['tables'][$table]['rows'];
                if (!$report['tables'][$table]['transactional']) {
                    $plain[] = $table;
                }
                $progress->advance(1, $table);
            }
            if ($plain) {
                $report['notices'][] = 'Таблицы без транзакций скопированы не на один момент времени: ' . implode(', ', $plain);
            }
            if ($this->objects) {
                foreach ($this->objects->collect($tables) as $object) {
                    $checkpoint();
                    $this->dumpObject($file, $object);
                    $report['objects'][] = strtolower($object['type']) . ' ' . $object['name'];
                }
                $report['warnings'] = array_merge($report['warnings'], $this->objects->getWarnings());
            }
            $file->write("SET FOREIGN_KEY_CHECKS=1;\n");
            $session->leave();
            $snapshot = false;
            $this->database->finishConsistentSnapshot(true);
        } catch (\Throwable $e) {
            if ($snapshot) {
                $session->leave();
                $this->database->finishConsistentSnapshot(false);
            }
            throw $e;
        } finally {
            $file->close();
        }
        $report['size'] = filesize($path) ?: 0;
        $report['checksum'] = hash_file('sha256', $path);
        return $report;
    }

    private function dumpTable(OutputFile $file, $table, $batchSize, callable $checkpoint)
    {
        $meta = $this->database->describeTable($table);
        if ($this->masker) {
            $this->masker->validateTable($table, $meta);
            $meta = ColumnInfo::withUnique($meta, $this->database->select('SHOW KEYS FROM ' . ColumnInfo::identifier($table)));
        }
        $id = ColumnInfo::identifier($table);
        $file->write($this->comment('Table ' . $table) . 'DROP TABLE IF EXISTS ' . $id . ";\n"
            . $this->database->getCreateTableSql($table) . ";\n");
        $rows = 0;
        $truncated = $this->masker && $this->masker->shouldTruncate($table);
        $quote = [$this->database, 'quote'];
        if (!$truncated) {
            foreach ($this->database->iterateRows($table, $batchSize) as $row) {
                $checkpoint();
                if ($this->masker) {
                    $row = $this->masker->maskRow($table, $row, $meta);
                }
                $values = [];
                foreach ($row as $column => $value) {
                    $values[ColumnInfo::identifier($column)] = ColumnInfo::literal(
                        $value,
                        isset($meta[$column]) ? $meta[$column] : [],
                        $quote
                    );
                }
                $file->write('INSERT INTO ' . $id . ' (' . implode(',', array_keys($values)) . ') VALUES (' . implode(',', $values) . ");\n");
                $rows++;
            }
        }
        $file->write("\n");
        return ['rows' => $rows, 'truncated' => $truncated, 'transactional' => $this->database->isTransactional($table)];
    }

    /** DELIMITER понимает и клиент mysql: дамп можно залить руками. */
    private function dumpObject(OutputFile $file, array $object)
    {
        $delimiter = '$$';
        while (strpos($object['sql'], $delimiter) !== false) {
            $delimiter .= '$';
        }
        $zone = $object['time_zone'] !== '' ? $object['time_zone'] : '+00:00';
        $file->write($this->comment($object['type'] . ' ' . $object['name'])
            . "SET SQL_MODE='" . preg_replace('/[^A-Z0-9_,]/i', '', $object['sql_mode']) . "';\n"
            . "SET TIME_ZONE='" . preg_replace('~[^A-Z0-9_+:/-]~i', '', $zone) . "';\n"
            . 'DROP ' . $object['type'] . ' IF EXISTS ' . ColumnInfo::identifier($object['name']) . ";\n"
            . 'DELIMITER ' . $delimiter . "\n" . $object['sql'] . "\n" . $delimiter . "\nDELIMITER ;\n\n");
    }

    private function comment($text)
    {
        return '-- ' . preg_replace('/[\r\n]+/', ' ', $text) . "\n";
    }
}
