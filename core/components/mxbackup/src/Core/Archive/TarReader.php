<?php

namespace MxBackup\Core\Archive;

use RuntimeException;

/**
 * Потоковый читатель tar.gz: ustar, длинные имена и размеры PAX, имена GNU.
 *
 * Один и тот же код проверяет свежий архив и восстанавливает из него, поэтому
 * «прошёл проверку» означает «восстановится».
 */
final class TarReader
{
    const BLOCK = 512;
    const MAX_META = 1048576;

    private $source;
    private $left = 0;
    private $padding = 0;

    public function __construct($path)
    {
        $this->source = new GzipSource($path);
    }

    /**
     * Следующий элемент либо null в конце архива. Непрочитанные данные
     * предыдущего пропускаются.
     *
     * @return array{name: string, size: int, mode: int, mtime: int, type: string}|null
     */
    public function next()
    {
        $this->skip();
        $long = [];
        while (true) {
            $header = $this->source->read(self::BLOCK);
            if (trim($header, "\0") === '') {
                $this->finish();
                return null;
            }
            $entry = $this->parseHeader($header);
            if (in_array($entry['type'], ['x', 'g', 'L'], true)) {
                if ($entry['size'] > self::MAX_META) {
                    throw new RuntimeException('Служебный заголовок tar превышает допустимый размер.');
                }
                $this->open($entry['size']);
                $body = $this->readAll();
                $this->skip();
                if ($entry['type'] === 'L') {
                    $long['path'] = rtrim($body, "\0");
                } elseif ($entry['type'] === 'x') {
                    $long = $this->parsePax($body) + $long;
                }
                continue;
            }
            if (isset($long['path'])) {
                $entry['name'] = $long['path'];
            }
            if (isset($long['size'])) {
                $entry['size'] = (int) $long['size'];
            }
            $this->open($entry['type'] === 'file' ? $entry['size'] : 0);
            return $entry;
        }
    }

    /** Очередная часть данных текущего элемента; пустая строка — данные кончились. */
    public function read($length = 1048576)
    {
        if ($this->left <= 0) {
            return '';
        }
        $data = $this->source->readSome(min($length, $this->left));
        if ($data === '') {
            throw new RuntimeException('Архив tar.gz оборван или повреждён.');
        }
        $this->left -= strlen($data);
        return $data;
    }

    public function readAll()
    {
        $data = '';
        while (($part = $this->read()) !== '') {
            $data .= $part;
        }
        return $data;
    }

    public function close()
    {
        $this->source->close();
    }

    private function open($size)
    {
        $this->left = $size;
        $this->padding = (self::BLOCK - $size % self::BLOCK) % self::BLOCK;
    }

    private function skip()
    {
        while ($this->read() !== '') {
            continue;
        }
        if ($this->padding) {
            $this->source->read($this->padding);
            $this->padding = 0;
        }
    }

    /** Дочитать поток: контрольная сумма gzip лежит после нулевых блоков. */
    private function finish()
    {
        while (($tail = $this->source->readSome(65536)) !== '') {
            if (trim($tail, "\0") !== '') {
                throw new RuntimeException('Архив tar.gz повреждён: данные после конца архива.');
            }
        }
    }

    private function parseHeader($header)
    {
        $stored = octdec(trim(substr($header, 148, 8), " \0"));
        $sum = array_sum(unpack('C*', substr_replace($header, '        ', 148, 8)));
        if ((int) $stored !== (int) $sum) {
            throw new RuntimeException('Архив tar.gz повреждён: неверный заголовок элемента.');
        }
        $name = $this->text(substr($header, 0, 100));
        // У GNU-архивов на месте prefix лежат другие поля.
        if (substr($header, 257, 6) === "ustar\0") {
            $prefix = $this->text(substr($header, 345, 155));
            $name = $prefix === '' ? $name : $prefix . '/' . $name;
        }
        $flag = $header[156];
        $type = $flag;
        if ($flag === '0' || $flag === "\0" || $flag === '7') {
            $type = 'file';
        } elseif ($flag === '5') {
            $type = 'directory';
        }
        return [
            'name' => $name,
            'size' => $this->number(substr($header, 124, 12)),
            'mode' => $this->number(substr($header, 100, 8)) & 0777,
            'mtime' => $this->number(substr($header, 136, 12)),
            'type' => $type,
        ];
    }

    private function text($field)
    {
        $end = strpos($field, "\0");
        return $end === false ? $field : substr($field, 0, $end);
    }

    private function number($field)
    {
        if ((ord($field[0]) & 0x80) !== 0) {
            // base-256 (GNU) для размеров больше 8 ГБ.
            $value = ord($field[0]) & 0x7f;
            for ($i = 1; $i < strlen($field); $i++) {
                $value = $value * 256 + ord($field[$i]);
            }
            return (int) $value;
        }
        return (int) octdec(trim($field, " \0"));
    }

    private function parsePax($body)
    {
        $values = [];
        $offset = 0;
        while ($offset < strlen($body)) {
            $space = strpos($body, ' ', $offset);
            $length = $space === false ? 0 : (int) substr($body, $offset, $space - $offset);
            if ($length <= 0 || $offset + $length > strlen($body)) {
                throw new RuntimeException('Архив tar.gz повреждён: неверный заголовок PAX.');
            }
            $record = substr($body, $space + 1, $length - ($space - $offset) - 2);
            $pair = explode('=', $record, 2);
            if (count($pair) === 2) {
                $values[$pair[0]] = $pair[1];
            }
            $offset += $length;
        }
        return $values;
    }
}
