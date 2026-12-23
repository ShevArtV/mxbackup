<?php

namespace MxBackup\Core\Storage;

/**
 * Ротация архивов одного профиля на диске.
 */
final class RetentionPolicy
{
    /**
     * @param string[] $protected Имена или пути архивов, которые нельзя трогать.
     * @return string[] Пути удалённых архивов.
     */
    public function cleanup($storagePath, $profile, $days, $count, $now = null, array $protected = [], $onlyPartial = false)
    {
        $storagePath = rtrim($storagePath, DIRECTORY_SEPARATOR);
        $archives = [];
        foreach (is_dir($storagePath) ? (scandir($storagePath) ?: []) : [] as $name) {
            $path = $storagePath . DIRECTORY_SEPARATOR . $name;
            if (strpos($name, 'mxbackup-') === 0 && is_file($path)) {
                $archives[] = ['name' => $name, 'modified' => filemtime($path) ?: 0];
            }
        }

        $deleted = [];
        $expired = (new RotationRule())->select(
            $archives,
            $profile,
            $days,
            $count,
            $now ?: time(),
            array_map('basename', $protected),
            $onlyPartial
        );
        foreach ($expired as $name) {
            $path = $storagePath . DIRECTORY_SEPARATOR . $name;
            if (@unlink($path)) {
                $deleted[] = $path;
            }
        }

        return $deleted;
    }
}
