<?php

namespace MxBackup\Core\Config;

/** Файлы установки, которым не место в архиве: секреты и то, где они могли остаться. */
final class PrivateFiles
{
    private $store;
    private $paths;

    public function __construct(ProfileStore $store)
    {
        $this->store = $store;
        // Файлы прежнего формата могли не удалиться при переносе.
        $this->paths = [$store->getSecrets()->getDirectory()];
        foreach (glob($store->getDirectory() . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
            if (preg_match('/^[a-z0-9_-]+\.php$/i', basename($file))) {
                $this->paths[] = $file;
            }
        }
    }

    /** Дополняет профили файла конфигурации секретами; файл с секретами внутри закрывает от архива. */
    public function complete(array $file, $path)
    {
        $path = (string) $path;
        $legacy = preg_replace('/\.json$/i', '.php', $path);
        if ($legacy !== $path && is_file($legacy)) {
            $this->paths[] = $legacy;
        }
        $profiles = isset($file['profiles']) && is_array($file['profiles']) ? $file['profiles'] : [];
        foreach ($profiles as $name => $profile) {
            if (!is_array($profile)) {
                continue;
            }
            list(, $secrets) = SecretStore::split($profile);
            if ($secrets) {
                $this->paths[] = $path;
            }
            $file['profiles'][$name] = $this->store->getSecrets()->fill($profile, $name);
        }

        return $file;
    }

    /** @return string[] Абсолютные пути. */
    public function paths()
    {
        return array_values(array_unique($this->paths));
    }
}
