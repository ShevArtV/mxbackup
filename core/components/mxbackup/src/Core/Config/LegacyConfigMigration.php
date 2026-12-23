<?php

namespace MxBackup\Core\Config;

use Throwable;

/**
 * Разовый перенос настроек прежних версий: .php в .json, пароли и ключи — в
 * отдельное хранилище. Выполняется установщиком пакета. Прежний файл удаляется
 * только после того, как новый прочитан и совпал с исходным.
 */
final class LegacyConfigMigration
{
    private $directory;
    private $errors = [];

    public function __construct($profileDirectory)
    {
        $this->directory = rtrim((string) $profileDirectory, '/\\');
    }

    /** @return string[] Ошибки: имя файла и причина. */
    public function getErrors()
    {
        return $this->errors;
    }

    /** @return string[] Имена перенесённых профилей. */
    public function profiles()
    {
        $moved = [];
        $store = new ProfileStore($this->directory);
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            if (!preg_match('/^[a-z0-9_-]+$/i', $name)) {
                continue;
            }
            try {
                $reader = new PhpArrayReader();
                $profile = $reader->read($file);
                // Окружение установщика и cron разное: такой файл читается при каждом запуске.
                if ($reader->usesEnvironment()) {
                    continue;
                }
                $profile['name'] = $name;
                // Профиль без признака активности прежде считался включённым.
                $profile['active'] = !array_key_exists('active', $profile) || !empty($profile['active']);
                $store->import($profile, $file);
                $this->remove($file);
                $moved[] = $name;
            } catch (Throwable $e) {
                $this->errors[] = basename($file) . ': ' . $e->getMessage();
            }
        }
        return $moved;
    }

    /** @return string|null Путь к новому файлу, если перенос состоялся. */
    public function configFile($path)
    {
        $path = (string) $path;
        if (strtolower(substr($path, -4)) !== '.php' || !is_file($path)) {
            return null;
        }
        $target = substr($path, 0, -4) . '.json';
        try {
            $reader = new PhpArrayReader();
            $config = $reader->read($path);
            if ($reader->usesEnvironment()) {
                return null;
            }
            $secrets = new SecretStore($this->directory);
            $profiles = isset($config['profiles']) && is_array($config['profiles']) ? $config['profiles'] : [];
            foreach ($profiles as $name => $profile) {
                if (!is_array($profile)) {
                    continue;
                }
                list($config['profiles'][$name], $values) = SecretStore::split($profile);
                if ($values) {
                    // Значения файла и раньше были главнее сохранённых в профиле.
                    $secrets->put($name, array_merge($secrets->get($name), $values));
                }
            }
            ConfigFile::write($target, $config, $path);
            if (ConfigFile::read($target) != $config) {
                throw new \RuntimeException('перенесённый файл не совпал с исходным.');
            }
            $this->remove($path);
            return $target;
        } catch (Throwable $e) {
            $this->errors[] = basename($path) . ': ' . $e->getMessage();
            return null;
        }
    }

    private function remove($file)
    {
        if (!@unlink($file)) {
            throw new \RuntimeException('прежний файл не удалён, удалите его вручную: в нём могут быть пароли.');
        }
    }
}
