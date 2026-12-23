<?php

namespace MxBackup\Core\Restore;

/**
 * Приведение INSERT из архивов прежних версий: там перечислены вычисляемые
 * колонки, а значения BIT записаны строкой.
 */
final class LegacyInsert
{
    const NAME = '`((?:[^`]|``)+)`';

    /** @var array<string, array{bit: array<string, true>, generated: array<string, true>}> */
    private $tables = [];

    public function remember($createTable)
    {
        if (!preg_match('/^CREATE\s+TABLE\s+' . self::NAME . '\s*\(/i', $createTable, $match)) {
            return;
        }
        $special = ['bit' => [], 'generated' => []];
        preg_match_all('/^\s*' . self::NAME . '\s+(\w+)(.*)$/m', $createTable, $columns, PREG_SET_ORDER);
        foreach ($columns as $column) {
            // Текст комментария и значения по умолчанию — не определение.
            $rest = preg_replace("/'(?:[^'\\\\]|''|\\\\.)*'/s", "''", $column[3]);
            if (strtolower($column[2]) === 'bit') {
                $special['bit'][$column[1]] = true;
            }
            if (preg_match('/\)?\s(?:GENERATED\s+ALWAYS\s+)?AS\s*\(/i', $rest)) {
                $special['generated'][$column[1]] = true;
            }
        }
        if ($special['bit'] || $special['generated']) {
            $this->tables[$match[1]] = $special;
        } else {
            unset($this->tables[$match[1]]);
        }
    }

    public function convert($sql)
    {
        if (!$this->tables || !preg_match('/^INSERT\s+INTO\s+' . self::NAME . '\s*\(/i', $sql, $match) || !isset($this->tables[$match[1]])) {
            return $sql;
        }
        $special = $this->tables[$match[1]];
        $list = '/\G\s*' . self::NAME . '\s*([,)])/';
        $offset = strlen($match[0]);
        $columns = [];
        while (preg_match($list, $sql, $part, 0, $offset)) {
            $columns[] = $part[1];
            $offset += strlen($part[0]);
            if ($part[2] === ')') {
                break;
            }
        }
        if (!preg_match('/\G\s*VALUES\s*\(/i', $sql, $part, 0, $offset)) {
            return $sql;
        }
        $values = $this->values($sql, $offset + strlen($part[0]));
        if ($values === null || count($values) !== count($columns)) {
            return $sql;
        }
        $names = [];
        $kept = [];
        foreach ($columns as $index => $column) {
            if (isset($special['generated'][$column])) {
                continue;
            }
            $value = $values[$index];
            if (isset($special['bit'][$column]) && preg_match("/^'(\d+)'$/", $value, $digits)) {
                $value = $digits[1];
            }
            $names[] = '`' . $column . '`';
            $kept[] = $value;
        }
        return 'INSERT INTO `' . $match[1] . '` (' . implode(',', $names) . ') VALUES (' . implode(',', $kept) . ')';
    }

    /** Значения одной строки до закрывающей скобки. */
    private function values($sql, $offset)
    {
        $values = [];
        $begin = $offset;
        $length = strlen($sql);
        while ($offset < $length) {
            $offset += strcspn($sql, "',)", $offset);
            if ($offset >= $length) {
                return null;
            }
            if ($sql[$offset] === "'") {
                $offset++;
                while ($offset < $length) {
                    $offset += strcspn($sql, "'\\", $offset);
                    if ($offset < $length && ($sql[$offset] === '\\' || substr($sql, $offset + 1, 1) === "'")) {
                        $offset += 2;
                        continue;
                    }
                    break;
                }
                $offset++;
                continue;
            }
            $values[] = trim(substr($sql, $begin, $offset - $begin));
            if ($sql[$offset] === ')') {
                return $values;
            }
            $begin = ++$offset;
        }
        return null;
    }
}
