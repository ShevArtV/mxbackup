<?php

namespace MxBackup\Core\Database;

/** Разбор строки SHOW COLUMNS: как колонку читать и как писать в дамп. */
final class ColumnInfo
{
    const HEX_LIMIT = 1048576;

    public static function type(array $meta)
    {
        $type = isset($meta['Type']) ? strtolower((string) $meta['Type']) : '';
        return preg_match('/^[a-z]+/', $type, $match) ? $match[0] : '';
    }

    /** Вычисляемую колонку сервер заполняет сам, вставлять в неё нельзя. */
    public static function isGenerated(array $meta)
    {
        $extra = isset($meta['Extra']) ? (string) $meta['Extra'] : '';
        return (bool) preg_match('/\b(?:VIRTUAL|STORED|PERSISTENT)\b/i', $extra);
    }

    public static function isBit(array $meta)
    {
        return self::type($meta) === 'bit';
    }

    public static function isBinary(array $meta)
    {
        return in_array(self::type($meta), [
            'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob',
            'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring',
            'multipolygon', 'geometrycollection', 'geomcollection',
        ], true);
    }

    /** Значения типа сравниваются на сервере точно — по ним можно листать таблицу. */
    public static function isSeekable(array $meta)
    {
        return in_array(self::type($meta), [
            'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal',
            'char', 'varchar', 'binary', 'varbinary', 'date', 'datetime', 'timestamp',
        ], true);
    }

    /**
     * Отметить колонки, входящие в уникальные ключи.
     *
     * @param array $keys Строки SHOW KEYS.
     */
    public static function withUnique(array $columns, array $keys)
    {
        foreach ($keys as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $name = isset($row['column_name']) ? (string) $row['column_name'] : '';
            if ((int) $row['non_unique'] === 0 && isset($columns[$name])) {
                $columns[$name]['Unique'] = true;
            }
        }
        return $columns;
    }

    /** Литерал SQL для значения колонки. */
    public static function literal($value, array $meta, callable $quote)
    {
        if ($value === null) {
            return 'NULL';
        }
        if (self::isBit($meta) && ctype_digit((string) $value)) {
            return (string) $value;
        }
        if (self::isBinary($meta) && (string) $value !== '') {
            return strlen($value) <= self::HEX_LIMIT ? '0x' . bin2hex($value) : '_binary ' . $quote($value);
        }
        return $quote($value);
    }

    public static function identifier($name)
    {
        return '`' . str_replace('`', '``', (string) $name) . '`';
    }
}
