<?php

namespace MxBackup\Core\Config;

use MxBackup\Core\Files\OutputFile;
use MxBackup\Core\Storage\DirectoryGuard;
use RuntimeException;

/** Чтение и атомарная запись файлов настроек. Содержимое только разбирается, но не исполняется. */
final class ConfigFile
{
    /** Первая строка служебных файлов .php: по прямому адресу веб-сервер отдаст пустоту. */
    const GUARD = "<?php exit; ?>\n";

    public static function read($path)
    {
        $source = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        if ($source === false) {
            throw new RuntimeException('Файл настроек недоступен для чтения: ' . basename($path));
        }
        if (strpos($source, self::GUARD) === 0) {
            $source = substr($source, strlen(self::GUARD));
        }
        $data = json_decode($source, true);
        if (!is_array($data)) {
            throw new RuntimeException('Файл настроек должен содержать JSON-объект: ' . basename($path));
        }
        return $data;
    }

    /**
     * @param string|null $like Файл или каталог, владельца которого перенять:
     *                          запись от root не должна закрыть файл от сайта.
     */
    public static function write($path, array $data, $like = null)
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            throw new RuntimeException('Настройки не записаны: недопустимая кодировка значений.');
        }
        $temporary = dirname($path) . DIRECTORY_SEPARATOR . '.mxbackup-' . bin2hex(random_bytes(6));
        try {
            OutputFile::put($temporary, (substr($path, -4) === '.php' ? self::GUARD : '') . $json . "\n");
            @chmod($temporary, 0640);
            self::adoptOwner($temporary, $like === null ? dirname($path) : $like);
            if (!@rename($temporary, $path)) {
                throw new RuntimeException('Не удалось заменить файл настроек: ' . basename($path));
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public static function ensureDirectory($directory)
    {
        if (!is_dir($directory)) {
            $parent = dirname($directory);
            if (!@mkdir($directory, 0750, true) && !is_dir($directory)) {
                throw new RuntimeException('Не удалось создать каталог настроек: ' . basename($directory));
            }
            self::adoptOwner($directory, $parent);
        }
        if (!is_writable($directory)) {
            throw new RuntimeException('Каталог настроек недоступен для записи: ' . basename($directory));
        }
        (new DirectoryGuard())->protect($directory);
    }

    private static function adoptOwner($path, $like)
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0 && file_exists($like)) {
            @chown($path, (int) fileowner($like));
            @chgrp($path, (int) filegroup($like));
        }
    }
}
