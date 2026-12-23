<?php

namespace MxBackup\Core\Archive;

use MxBackup\Core\Progress\NullProgress;
use MxBackup\Core\Progress\ProgressInterface;
use RuntimeException;

/** Однопроходный POSIX ustar writer без промежуточного несжатого TAR. */
final class TarGzStreamWriter
{
    /** Файлы до этого размера читаются в память целиком: длина известна точно. */
    const IN_MEMORY = 8388608;
    const ATTEMPTS = 3;

    private $stream;
    /** @var PackReport */
    private $report;
    private $checkpoint;

    /** @return PackReport */
    public function write($path, iterable $files, $sqlPath, $manifestPath, ?callable $checkpoint = null, ?ProgressInterface $progress = null)
    {
        if (!function_exists('gzopen')) {
            throw new RuntimeException('Для tar.gz требуется расширение zlib.');
        }
        $progress = $progress ?: new NullProgress();
        $this->checkpoint = $checkpoint;
        $this->report = new PackReport();
        $this->stream = gzopen($path, 'wb6');
        if ($this->stream === false) {
            throw new RuntimeException('Не удалось создать tar.gz: ' . $path);
        }

        try {
            foreach ($files as $file) {
                $this->addSiteFile($file['absolute'], 'site/' . $file['relative']);
                $progress->advance(1, $file['relative']);
            }
            $this->addOwnFile($sqlPath, 'database.sql');
            $progress->advance(1, 'database.sql');
            $this->addOwnFile($manifestPath, 'mxbackup-manifest.json');
            $progress->advance(1, 'mxbackup-manifest.json');
            $this->writeAll(str_repeat("\0", 1024));
            if (!gzclose($this->stream)) {
                throw new RuntimeException('Не удалось завершить tar.gz: ' . $path);
            }
            $this->stream = null;
        } catch (\Throwable $e) {
            if (is_resource($this->stream)) {
                gzclose($this->stream);
            }
            $this->stream = null;
            @unlink($path);
            throw $e;
        }

        return $this->report;
    }

    /**
     * Файл сайта. Всё, что с ним случится по дороге, — не повод терять копию:
     * отметка уходит в PackReport, а архив остаётся правильным.
     */
    private function addSiteFile($source, $entry)
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            clearstatcache(true, $source);
            if (!is_file($source)) {
                $attempt === 1 ? $this->report->missing($entry) : $this->report->changed($entry);
                return;
            }
            $handle = @fopen($source, 'rb');
            if ($handle === false) {
                $this->report->unreadable($entry);
                return;
            }
            try {
                $complete = $this->writeEntry($handle, $source, $entry);
            } finally {
                fclose($handle);
            }
            if ($complete) {
                return;
            }
            // Файл укоротили, пока он читался: в архиве он дополнен нулями.
            // Пишем ещё раз — при распаковке действует последняя запись.
            $this->report->changed($entry);
        }
        $this->report->unreadable($entry);
    }

    private function addOwnFile($source, $entry)
    {
        $handle = fopen($source, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть файл: ' . $entry);
        }
        try {
            if (!$this->writeEntry($handle, $source, $entry)) {
                throw new RuntimeException('Не удалось прочитать файл целиком: ' . $entry);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Размер пишется в заголовок до данных, поэтому данных должно быть ровно
     * столько. Небольшой файл читается целиком заранее, у большого лишнее
     * отбрасывается, а нехватка дополняется нулями.
     *
     * @return bool Содержимое прочитано полностью.
     */
    private function writeEntry($handle, $source, $entry)
    {
        $this->check();
        $before = fstat($handle);
        if ($before === false) {
            throw new RuntimeException('Не удалось определить размер файла: ' . $entry);
        }
        $size = (int) $before['size'];
        $content = null;
        if ($size <= self::IN_MEMORY) {
            $content = $this->readExact($handle, $size);
            if (strlen($content) !== $size) {
                $size = strlen($content);
            }
        }
        $this->writeEntryHeader($entry, $size, (int) $before['mtime'], (int) $before['mode'] & 0777);
        $complete = true;
        if ($content !== null) {
            $this->writeAll($content);
        } else {
            $left = $size;
            while ($left > 0) {
                $chunk = $this->readExact($handle, min(1048576, $left));
                if ($chunk === '') {
                    $complete = false;
                    $chunk = str_repeat("\0", min(1048576, $left));
                }
                $this->writeAll($chunk);
                $left -= strlen($chunk);
                $this->check();
            }
        }
        $this->pad($size);
        clearstatcache(true, $source);
        $after = @stat($source);
        if ($after === false || $after['size'] !== $before['size'] || $after['mtime'] !== $before['mtime']) {
            $this->report->changed($entry);
        } elseif ($size !== (int) $before['size']) {
            // Файл прежний, а прочитался не весь: это сбой чтения.
            $complete = false;
        }
        $this->report->added($entry, $size);
        return $complete;
    }

    private function readExact($handle, $length)
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = @fread($handle, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    private function writeEntryHeader($entry, $size, $mtime, $mode)
    {
        $pax = [];
        list($name, $prefix) = $this->splitPath($entry);
        if ($name === null) {
            $pax['path'] = $entry;
            $name = $this->fallbackName($entry);
            $prefix = '';
        }
        if ($size > 077777777777) {
            $pax['size'] = (string) $size;
        }
        if ($pax) {
            $body = $this->paxBody($pax);
            $this->writeHeader('PaxHeaders.mxbackup/' . substr($this->fallbackName($entry), -79), '', strlen($body), time(), 0644, 'x');
            $this->writeAll($body);
            $this->pad(strlen($body));
        }
        $this->writeHeader($name, $prefix, min($size, 077777777777), max(0, $mtime), $mode ?: 0644, '0');
    }

    private function writeHeader($name, $prefix, $size, $mtime, $mode, $type)
    {
        $header = str_pad(substr($name, 0, 100), 100, "\0")
            . $this->octal($mode, 8)
            . $this->octal(0, 8)
            . $this->octal(0, 8)
            . $this->octal($size, 12)
            . $this->octal($mtime, 12)
            . str_repeat(' ', 8)
            . $type
            . str_repeat("\0", 100)
            . "ustar\0"
            . "00"
            . str_pad('mxbackup', 32, "\0")
            . str_pad('mxbackup', 32, "\0")
            . $this->octal(0, 8)
            . $this->octal(0, 8)
            . str_pad(substr($prefix, 0, 155), 155, "\0")
            . str_repeat("\0", 12);
        $checksum = array_sum(unpack('C*', $header));
        $header = substr_replace($header, sprintf("%06o\0 ", $checksum), 148, 8);
        $this->writeAll($header);
    }

    private function splitPath($path)
    {
        if (strlen($path) <= 100) {
            return [$path, ''];
        }
        $offset = strlen($path);
        while (($offset = strrpos(substr($path, 0, $offset), '/')) !== false) {
            $prefix = substr($path, 0, $offset);
            $name = substr($path, $offset + 1);
            if (strlen($prefix) <= 155 && strlen($name) <= 100) {
                return [$name, $prefix];
            }
        }
        return [null, null];
    }

    private function fallbackName($path)
    {
        $base = basename($path);
        return substr($base !== '' ? $base : 'file', -100);
    }

    private function paxBody(array $values)
    {
        $body = '';
        foreach ($values as $key => $value) {
            $record = $key . '=' . $value . "\n";
            $length = strlen($record) + 3;
            while (strlen((string) $length) + 1 + strlen($record) !== $length) {
                $length = strlen((string) $length) + 1 + strlen($record);
            }
            $body .= $length . ' ' . $record;
        }
        return $body;
    }

    private function octal($value, $length)
    {
        return str_pad(sprintf('%o', (int) $value), $length - 1, '0', STR_PAD_LEFT) . "\0";
    }

    private function pad($size)
    {
        $remainder = $size % 512;
        if ($remainder) {
            $this->writeAll(str_repeat("\0", 512 - $remainder));
        }
    }

    private function writeAll($data)
    {
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = gzwrite($this->stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Ошибка записи tar.gz.');
            }
            $offset += $written;
        }
    }

    private function check()
    {
        if ($this->checkpoint) {
            ($this->checkpoint)();
        }
    }
}
