<?php

namespace MxBackup\Core\Restore;

use RuntimeException;

/** Чтение database.sql по одному выражению: строки, комментарии, DELIMITER. */
final class SqlStatementReader
{
    const CHUNK = 1048576;

    private $handle;
    private $buffer = '';
    private $start = 0;
    private $pos = 0;
    private $eof = false;
    private $delimiter = ';';
    private $bytes = 0;

    public function __construct($path)
    {
        $handle = fopen((string) $path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть database.sql.');
        }
        $this->handle = $handle;
    }

    public function getBytes()
    {
        return $this->bytes;
    }

    public function close()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    /** Следующее выражение без завершающего разделителя либо null. */
    public function next()
    {
        $this->start = $this->pos;
        $empty = true;
        while (true) {
            if (strlen($this->buffer) - $this->pos < 64) {
                $this->load();
            }
            if ($this->pos >= strlen($this->buffer)) {
                if (!$empty) {
                    throw new RuntimeException('database.sql обрывается до завершения SQL-выражения.');
                }
                return null;
            }
            $char = $this->buffer[$this->pos];
            if ($empty && ctype_space($char)) {
                $this->start = ++$this->pos;
                continue;
            }
            if ($this->skipComment($char)) {
                if ($empty) {
                    $this->start = $this->pos;
                }
                continue;
            }
            if ($empty && strncasecmp(substr($this->buffer, $this->pos, 10), 'DELIMITER ', 10) === 0) {
                $this->readDelimiter();
                continue;
            }
            if (substr_compare($this->buffer, $this->delimiter, $this->pos, strlen($this->delimiter)) === 0) {
                $sql = substr($this->buffer, $this->start, $this->pos - $this->start);
                $this->pos += strlen($this->delimiter);
                if ($empty) {
                    $this->start = $this->pos;
                    continue;
                }
                return rtrim($sql);
            }
            $empty = false;
            if ($char === "'" || $char === '"' || $char === '`') {
                $this->skipQuoted($char);
                continue;
            }
            $this->pos++;
            if ($this->pos < strlen($this->buffer)) {
                $this->pos += strcspn($this->buffer, "'\"`#-/" . $this->delimiter[0], $this->pos);
            }
        }
    }

    private function skipComment($char)
    {
        $two = substr($this->buffer, $this->pos, 2);
        if ($char === '#' || ($two === '--' && ctype_space(substr($this->buffer, $this->pos + 2, 1) ?: ' '))) {
            $this->skipPast("\n", true);
            return true;
        }
        if ($two === '/*') {
            $this->pos += 2;
            $this->skipPast('*/', false);
            return true;
        }
        return false;
    }

    private function skipPast($needle, $endAllowed)
    {
        while (($found = strpos($this->buffer, $needle, $this->pos)) === false) {
            $this->pos = max($this->pos, strlen($this->buffer) - strlen($needle) + 1);
            if (!$this->load()) {
                if (!$endAllowed) {
                    throw new RuntimeException('database.sql обрывается внутри комментария.');
                }
                $this->pos = strlen($this->buffer);
                return;
            }
        }
        $this->pos = $found + strlen($needle);
    }

    private function skipQuoted($quote)
    {
        $stop = $quote === '`' ? '`' : $quote . '\\';
        $this->pos++;
        while (true) {
            while (strlen($this->buffer) - $this->pos < 2 && $this->load()) {
                continue;
            }
            if ($this->pos >= strlen($this->buffer)) {
                throw new RuntimeException('database.sql обрывается до завершения SQL-выражения.');
            }
            $this->pos += strcspn($this->buffer, $stop, $this->pos);
            if (strlen($this->buffer) - $this->pos < 2 && !$this->eof) {
                continue;
            }
            if ($this->pos >= strlen($this->buffer)) {
                continue;
            }
            $next = substr($this->buffer, $this->pos + 1, 1);
            if ($this->buffer[$this->pos] === '\\' || $next === $quote) {
                $this->pos += 2;
                continue;
            }
            $this->pos++;
            return;
        }
    }

    private function readDelimiter()
    {
        $from = $this->pos + 10;
        $end = strpos($this->buffer, "\n", $from);
        $value = trim(substr($this->buffer, $from, ($end === false ? strlen($this->buffer) : $end) - $from));
        if ($value === '' || strlen($value) > 32) {
            throw new RuntimeException('database.sql содержит неверный DELIMITER.');
        }
        $this->delimiter = $value;
        $this->pos = $end === false ? strlen($this->buffer) : $end + 1;
        $this->start = $this->pos;
    }

    private function load()
    {
        if ($this->eof) {
            return false;
        }
        if ($this->start > 0) {
            $this->buffer = (string) substr($this->buffer, $this->start);
            $this->pos -= $this->start;
            $this->start = 0;
        }
        $chunk = fread($this->handle, self::CHUNK);
        if ($chunk === false || ($chunk === '' && !feof($this->handle))) {
            throw new RuntimeException('Ошибка чтения database.sql.');
        }
        if ($chunk === '') {
            $this->eof = true;
            return false;
        }
        $this->bytes += strlen($chunk);
        $this->buffer .= $chunk;
        return true;
    }
}
