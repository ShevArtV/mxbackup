<?php

namespace MxBackup\Core\Storage;

/**
 * Каталог хранения профиля: настройка профиля, затем общая, затем `backups`
 * рядом с сайтом. Проверяется до создания и после (ссылки в пути).
 */
final class StoragePathResolver
{
    /** Каталог из настроек как есть, без проверок. */
    public function configured(array $config, $siteRoot)
    {
        $webRoot = !empty($config['web_root']) ? (string) $config['web_root'] : $siteRoot;
        $profile = isset($config['profile']) && is_array($config['profile']) ? $config['profile'] : [];
        $path = isset($profile['storage_path']) ? trim((string) $profile['storage_path']) : '';
        if ($path === '') {
            $path = isset($config['storage_path']) ? trim((string) $config['storage_path']) : '';
        }
        if ($path === '') {
            $path = $this->defaultPath($siteRoot, $webRoot);
        }

        return $path;
    }

    public function resolve(array $config, $siteRoot, $create = true)
    {
        $path = $this->configured($config, $siteRoot);
        $webRoot = !empty($config['web_root']) ? (string) $config['web_root'] : $siteRoot;
        $allowWeb = !empty($config['allow_web_storage']);
        $validator = new PathValidator();
        $path = $validator->validateCandidate($path, $siteRoot, $allowWeb);
        if (!$create) {
            return $path;
        }
        (new LocalStorage())->ensureDirectory($path);

        $path = $validator->validate($path, $siteRoot, $allowWeb);
        (new DirectoryGuard())->protect($path, [$siteRoot, $webRoot]);

        return $path;
    }

    /**
     * Рядом с корнем веб-сервера, а не сайта: для сайта в подпапке это разные
     * места. Каталог, которым профиль уже пользуется, не меняется.
     */
    private function defaultPath($siteRoot, $webRoot)
    {
        $previous = dirname($siteRoot) . DIRECTORY_SEPARATOR . 'backups';

        return is_dir($previous) ? $previous : dirname($webRoot) . DIRECTORY_SEPARATOR . 'backups';
    }
}
