<?php

namespace MxBackup\Core\Storage;

use RuntimeException;

/**
 * Проверка места до упаковки. Считается только то, что заведомо не сожмётся:
 * оценка снизу не остановит копию, которая поместилась бы.
 */
final class DiskSpace
{
    const PACKED = '/\.(jpe?g|png|gif|webp|avif|mp4|m4v|webm|mov|mp3|ogg|zip|gz|tgz|bz2|xz|7z|rar|woff2?)$/i';

    private $free;

    /** @param callable|null $free Свободное место каталога: для тестов. */
    public function __construct(?callable $free = null)
    {
        $this->free = $free ?: static function ($path) {
            return function_exists('disk_free_space') ? @disk_free_space($path) : false;
        };
    }

    /** @param array[] $files Файлы копии с полями `relative` и `size`. */
    public function assertFits($directory, array $files)
    {
        $free = call_user_func($this->free, $directory);
        if ($free === false || $free === null) {
            return;
        }
        $needed = 0;
        foreach ($files as $file) {
            if (preg_match(self::PACKED, $file['relative'])) {
                $needed += $file['size'];
            }
        }
        if ($needed > $free) {
            throw new RuntimeException(sprintf(
                'Недостаточно места в каталоге хранения: нужно не меньше %s, свободно %s.',
                $this->format($needed),
                $this->format($free)
            ));
        }
    }

    private function format($bytes)
    {
        return number_format($bytes / 1048576, 1, ',', ' ') . ' МБ';
    }
}
