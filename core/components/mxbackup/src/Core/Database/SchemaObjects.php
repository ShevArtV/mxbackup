<?php

namespace MxBackup\Core\Database;

use MxBackup\Core\Contract\DatabaseAdapterInterface;

/**
 * Всё, что есть в базе кроме таблиц: функции, процедуры, представления,
 * триггеры и события. Без них восстановленный сайт работает не как прежний.
 */
final class SchemaObjects
{
    private $database;
    private $include;
    private $exclude;
    private $warnings = [];

    public function __construct(DatabaseAdapterInterface $database, array $include = ['*'], array $exclude = [])
    {
        $this->database = $database;
        $this->include = $include;
        $this->exclude = $exclude;
    }

    /**
     * @param string[] $tables Таблицы, попавшие в копию.
     * @return array<int, array{type: string, name: string, sql: string, sql_mode: string, time_zone: string}>
     */
    public function collect(array $tables)
    {
        $this->warnings = [];
        $objects = array_merge($this->routines(), $this->views(), $this->triggers($tables), $this->events());
        $other = $this->names("SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_TYPE NOT IN ('BASE TABLE', 'SYSTEM VERSIONED', 'VIEW', 'SYSTEM VIEW')");
        foreach ($other as $name) {
            $this->warnings[] = 'Объект базы не поддерживается и в копию не попал: ' . $name;
        }
        return $objects;
    }

    public function getWarnings()
    {
        return $this->warnings;
    }

    /** @return string[] Имена триггеров, которые есть в базе сейчас. */
    public function triggerNames()
    {
        $names = [];
        foreach ($this->database->select('SELECT TRIGGER_NAME AS name FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()') as $row) {
            $names[] = (string) $row['name'];
        }
        return $names;
    }

    private function routines()
    {
        $result = [];
        foreach (['FUNCTION', 'PROCEDURE'] as $type) {
            $names = $this->names('SELECT ROUTINE_NAME AS name FROM information_schema.ROUTINES'
                . " WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = '" . $type . "'");
            foreach ($names as $name) {
                $result[] = $this->definition($type, $name, 'create ' . strtolower($type));
            }
        }
        return array_values(array_filter($result));
    }

    private function views()
    {
        $views = [];
        foreach ($this->names('SELECT TABLE_NAME AS name FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()') as $name) {
            $view = $this->definition('VIEW', $name, 'create view');
            if ($view) {
                $views[$name] = $view;
            }
        }
        $ordered = [];
        foreach (array_keys($views) as $name) {
            $this->place((string) $name, $views, $ordered);
        }
        return array_values($ordered);
    }

    /** Представление кладётся после тех, из которых читает. */
    private function place($name, array $views, array &$ordered, array $path = [])
    {
        if (isset($ordered[$name]) || isset($path[$name])) {
            return;
        }
        $path[$name] = true;
        foreach (array_keys($views) as $other) {
            if ((string) $other !== $name && strpos($views[$name]['sql'], ColumnInfo::identifier($other)) !== false) {
                $this->place((string) $other, $views, $ordered, $path);
            }
        }
        $ordered[$name] = $views[$name];
    }

    private function triggers(array $tables)
    {
        $result = [];
        $rows = $this->database->select('SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS tbl FROM information_schema.TRIGGERS'
            . ' WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_ORDER');
        foreach ($rows as $row) {
            if (in_array((string) $row['tbl'], $tables, true)) {
                $result[] = $this->definition('TRIGGER', (string) $row['name'], 'sql original statement');
            }
        }
        return array_values(array_filter($result));
    }

    private function events()
    {
        $result = [];
        foreach ($this->names('SELECT EVENT_NAME AS name FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()') as $name) {
            $result[] = $this->definition('EVENT', $name, 'create event');
        }
        return array_values(array_filter($result));
    }

    private function names($sql)
    {
        $names = [];
        foreach ($this->database->select($sql) as $row) {
            $names[] = (string) $row['name'];
        }
        return (new TableSelector())->select($names, $this->include, $this->exclude);
    }

    private function definition($type, $name, $column)
    {
        try {
            $rows = $this->database->select('SHOW CREATE ' . $type . ' ' . ColumnInfo::identifier($name));
            $row = $rows ? array_change_key_case($rows[0], CASE_LOWER) : [];
        } catch (\Throwable $e) {
            $row = [];
        }
        // Без прав на определение сервер отвечает NULL, а не ошибкой.
        if (empty($row[$column])) {
            $this->warnings[] = 'Нет прав на чтение определения, объект в копию не попал: ' . strtolower($type) . ' ' . $name;
            return null;
        }
        return [
            'type' => $type,
            'name' => $name,
            'sql' => $this->withPlainName($type, $name, $this->withoutDefiner((string) $row[$column])),
            'sql_mode' => isset($row['sql_mode']) ? (string) $row['sql_mode'] : '',
            'time_zone' => isset($row['time_zone']) ? (string) $row['time_zone'] : '',
        ];
    }

    /** Триггер сервер хранит дословно, как его набрали: имя без кавычек, с базой впереди. */
    private function withPlainName($type, $name, $sql)
    {
        if ($type !== 'TRIGGER') {
            return $sql;
        }
        $part = '(?:`(?:[^`]|``)*`|[\w$\x80-\xff]+)';
        $head = '/^CREATE\s+(?:OR\s+REPLACE\s+)?TRIGGER\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $part . '(?:\s*\.\s*' . $part . ')?/i';
        return preg_replace_callback($head, static function () use ($name) {
            return 'CREATE TRIGGER ' . ColumnInfo::identifier($name);
        }, $sql, 1);
    }

    /** Владелец с другого сервера не существует: владельцем станет тот, кто восстанавливает. */
    private function withoutDefiner($sql)
    {
        $part = '(?:`(?:[^`]|``)*`|\'[^\']*\'|[^\s@`\']+)';
        return preg_replace('/^(CREATE\b[^`(]*?)\s+DEFINER\s*=\s*' . $part . '(?:@' . $part . ')?/i', '$1', $sql, 1);
    }
}
