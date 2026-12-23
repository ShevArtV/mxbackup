<?php

namespace MxBackup\Core\Archive;

use RuntimeException;

/**
 * Строгое чтение gzip: обрыв, неверная контрольная сумма и лишний хвост —
 * ошибка. `gzread()` в тех же случаях молча отдаёт короткий ответ.
 */
final class GzipSource
{
    const CHUNK = 262144;

    private $handle;
    private $context;
    private $buffer = '';
    private $offset = 0;
    private $ended = false;

    public function __construct($path)
    {
        if (!function_exists('inflate_init')) {
            throw new RuntimeException('Для tar.gz требуется расширение zlib.');
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть tar.gz.');
        }
        $this->handle = $handle;
        $this->context = inflate_init(ZLIB_ENCODING_GZIP);
    }

    /** Ровно $length байт либо исключение. */
    public function read($length)
    {
        $data = '';
        while ($length > 0) {
            $part = $this->readSome($length);
            if ($part === '') {
                throw new RuntimeException('Архив tar.gz оборван или повреждён.');
            }
            $data .= $part;
            $length -= strlen($part);
        }
        return $data;
    }

    /** До $length байт; пустая строка — конец потока. */
    public function readSome($length)
    {
        while ($this->offset >= strlen($this->buffer)) {
            if (!$this->fill()) {
                return '';
            }
        }
        $part = substr($this->buffer, $this->offset, $length);
        $this->offset += strlen($part);
        return $part;
    }

    public function close()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
        $this->buffer = '';
    }

    private function fill()
    {
        $this->buffer = '';
        $this->offset = 0;
        if ($this->ended) {
            return false;
        }
        $chunk = fread($this->handle, self::CHUNK);
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException('Архив tar.gz оборван: поток не завершён.');
        }
        $before = inflate_get_read_len($this->context);
        $data = @inflate_add($this->context, $chunk);
        if ($data === false) {
            throw new RuntimeException('Архив tar.gz повреждён: данные не распаковываются.');
        }
        if (inflate_get_status($this->context) === ZLIB_STREAM_END) {
            $this->ended = true;
            $consumed = inflate_get_read_len($this->context) - $before;
            if ($consumed < strlen($chunk) || fread($this->handle, 1) !== '') {
                throw new RuntimeException('Архив tar.gz повреждён: лишние данные после конца потока.');
            }
        }
        $this->buffer = $data;
        return true;
    }
}
