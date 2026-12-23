<?php

namespace MxBackup\Core\Archive;

use RuntimeException;
use ZipArchive;

/**
 * Чтение элемента открытого ZIP частями, одинаково на всех версиях PHP.
 *
 * До PHP 8 ZipArchive::getStream() заново открывает архив на каждый элемент и
 * не знает пароля. Поэтому обычные файлы читаются по индексу целиком, а
 * потоком — только крупные.
 */
final class ZipEntryReader
{
    const IN_MEMORY_LIMIT = 4194304;

    private $zip;
    private $path;
    private $password;

    public function __construct(ZipArchive $zip, $path, $password = null)
    {
        $this->zip = $zip;
        $this->path = (string) $path;
        $this->password = (string) $password;
        if ($this->password !== '') {
            $zip->setPassword($this->password);
        }
    }

    /**
     * Передаёт содержимое в $sink и возвращает прочитанный размер.
     */
    public function read($index, callable $sink)
    {
        $stat = $this->zip->statIndex($index);
        if (!$stat) {
            throw new RuntimeException('элемент не читается: #' . $index);
        }
        $name = (string) $stat['name'];
        if ((int) $stat['size'] === 0) {
            return 0;
        }
        if ((int) $stat['size'] <= self::IN_MEMORY_LIMIT) {
            $content = $this->zip->getFromIndex($index);
            if ($content === false) {
                throw new RuntimeException('элемент не читается: ' . $name);
            }
            $size = strlen($content);
            $sink($content);
        } else {
            $size = $this->stream($name, $sink);
        }
        if ($size !== (int) $stat['size']) {
            throw new RuntimeException('элемент повреждён: ' . $name);
        }
        return $size;
    }

    private function stream($name, callable $sink)
    {
        $stream = PHP_VERSION_ID >= 80000
            ? $this->zip->getStream($name)
            : @fopen('zip://' . $this->path . '#' . $name, 'rb', false, $this->context());
        if (!$stream) {
            throw new RuntimeException('элемент не читается: ' . $name);
        }
        $size = 0;
        try {
            while (!feof($stream)) {
                $chunk = @fread($stream, 1048576);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $size += strlen($chunk);
                $sink($chunk);
            }
        } finally {
            fclose($stream);
        }
        return $size;
    }

    private function context()
    {
        return stream_context_create($this->password === '' ? [] : ['zip' => ['password' => $this->password]]);
    }
}
