<?php

namespace MxBackup\Core\Config;

use RuntimeException;

final class ConfigLoader
{
    public function load($path)
    {
        $path = trim((string)$path);
        if ($path === '') {
            return [];
        }
        $path = self::locate($path);
        // Неперенесённый файл прежней версии читается как данные, без исполнения.
        if (strtolower(substr($path, -4)) === '.php') {
            return (new PhpArrayReader())->read($path);
        }
        if (strtolower(substr($path, -5)) !== '.json') {
            throw new RuntimeException('Файл конфигурации должен быть в формате JSON (.json): ' . basename($path));
        }

        return ConfigFile::read($path);
    }

    /**
     * Прежний путь к .php ведёт на перенесённый рядом .json, чтобы задания cron
     * и настройки не пришлось править вместе с обновлением.
     */
    public static function locate($path)
    {
        $path = (string) $path;
        if (strtolower(substr($path, -4)) === '.php') {
            $json = substr($path, 0, -4) . '.json';
            if (is_file($json)) {
                return $json;
            }
        }
        return $path;
    }
}
