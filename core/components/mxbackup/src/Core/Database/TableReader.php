<?php

namespace MxBackup\Core\Database;

use MxBackup\Core\Contract\DatabaseAdapterInterface;

/**
 * Чтение таблицы порциями в определённом порядке.
 *
 * Без порядка LIMIT/OFFSET на живой таблице пропускает и повторяет строки.
 * Листаем по первичному (или уникальному) ключу: каждая порция начинается с
 * последнего прочитанного значения, поэтому и скорость не падает к концу.
 */
final class TableReader
{
    private $database;

    public function __construct(DatabaseAdapterInterface $database)
    {
        $this->database = $database;
    }

    public function rows($table, $batchSize)
    {
        $batchSize = max(1, (int) $batchSize);
        $meta = $this->database->describeTable($table);
        $columns = [];
        foreach ($meta as $name => $column) {
            if (ColumnInfo::isGenerated($column)) {
                continue;
            }
            $id = ColumnInfo::identifier($name);
            // Число вместо сырых байтов: так значение BIT переносимо.
            $columns[] = ColumnInfo::isBit($column) ? $id . '+0 AS ' . $id : $id;
        }
        if (!$columns) {
            return;
        }
        $key = $this->orderKey($table, $meta);
        $seekable = $key !== [];
        foreach ($key as $name) {
            $seekable = $seekable && ColumnInfo::isSeekable($meta[$name]) && !ColumnInfo::isGenerated($meta[$name]);
        }
        $base = 'SELECT ' . implode(',', $columns) . ' FROM ' . ColumnInfo::identifier($table);
        $order = $key ? ' ORDER BY ' . implode(',', array_map([ColumnInfo::class, 'identifier'], $key)) : '';
        $offset = 0;
        $last = null;
        do {
            $where = $seekable && $last !== null ? ' WHERE ' . $this->after($key, $last, $meta) : '';
            $limit = ' LIMIT ' . $batchSize . ($seekable ? '' : ' OFFSET ' . $offset);
            $rows = $this->database->select($base . $where . $order . $limit);
            foreach ($rows as $row) {
                yield $row;
                $last = $row;
            }
            $offset += count($rows);
        } while (count($rows) === $batchSize);
    }

    /** @return string[] */
    private function orderKey($table, array $meta)
    {
        $keys = [];
        foreach ($this->database->select('SHOW KEYS FROM ' . ColumnInfo::identifier($table)) as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            if ((int) $row['non_unique'] !== 0) {
                continue;
            }
            $name = (string) $row['key_name'];
            $column = isset($row['column_name']) ? (string) $row['column_name'] : '';
            // Ключ по части колонки, по выражению или с NULL порядок не задаёт.
            if (!isset($meta[$column]) || !empty($row['sub_part']) || strtoupper((string) $row['null']) === 'YES') {
                $keys[$name] = false;
            } elseif (!isset($keys[$name]) || $keys[$name] !== false) {
                $keys[$name][(int) $row['seq_in_index']] = $column;
            }
        }
        $keys = array_filter($keys);
        $key = isset($keys['PRIMARY']) ? $keys['PRIMARY'] : ($keys ? reset($keys) : []);
        ksort($key);
        return array_values($key);
    }

    /** (a > x) OR (a = x AND b > y): в отличие от сравнения кортежей идёт по индексу. */
    private function after(array $key, array $last, array $meta)
    {
        $quote = [$this->database, 'quote'];
        $variants = [];
        $equal = [];
        foreach ($key as $name) {
            $id = ColumnInfo::identifier($name);
            $value = ColumnInfo::literal($last[$name], $meta[$name], $quote);
            $variants[] = '(' . implode(' AND ', array_merge($equal, [$id . ' > ' . $value])) . ')';
            $equal[] = $id . ' = ' . $value;
        }
        return implode(' OR ', $variants);
    }
}
