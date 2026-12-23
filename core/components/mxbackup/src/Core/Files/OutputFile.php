<?php

namespace MxBackup\Core\Files;

use RuntimeException;

/** Запись в файл, где нехватка места — ошибка, а не молча укороченный файл. */
final class OutputFile
{
    private $handle;
    private $name;

    public function __construct($path)
    {
        $this->name = basename((string) $path);
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Не удалось создать файл: ' . $this->name);
        }
        $this->handle = $handle;
    }

    public function write($data)
    {
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = @fwrite($this->handle, $offset ? substr($data, $offset) : $data);
            if (!$written) {
                throw new RuntimeException('Не удалось записать файл ' . $this->name . ': проверьте свободное место.');
            }
            $offset += $written;
        }
    }

    public function close()
    {
        if (is_resource($this->handle)) {
            $flushed = fflush($this->handle);
            $closed = fclose($this->handle);
            $this->handle = null;
            if (!$flushed || !$closed) {
                throw new RuntimeException('Не удалось завершить запись файла ' . $this->name . '.');
            }
        }
    }

    public static function put($path, $data)
    {
        $file = new self($path);
        try {
            $file->write($data);
        } finally {
            $file->close();
        }
    }
}
