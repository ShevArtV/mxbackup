<?php

namespace MxBackup\Core\Storage;

/**
 * Каталог хранения профиля: настройка профиля, затем общая, затем `backups`
 * рядом с сайтом. Проверяется до создания и после (ссылки в пути).
 */
final class StoragePathResolver
{
    public function resolve(array $config, $siteRoot, $create = true)
    {
        $profile = isset($config['profile']) && is_array($config['profile']) ? $config['profile'] : [];
        $path = isset($profile['storage_path']) ? trim((string) $profile['storage_path']) : '';
        if ($path === '') {
            $path = isset($config['storage_path']) ? trim((string) $config['storage_path']) : '';
        }
        if ($path === '') {
            $path = dirname($siteRoot) . DIRECTORY_SEPARATOR . 'backups';
        }

        $allowWeb = !empty($config['allow_web_storage']);
        $validator = new PathValidator();
        $path = $validator->validateCandidate($path, $siteRoot, $allowWeb);
        if (!$create) {
            return $path;
        }
        (new LocalStorage())->ensureDirectory($path);

        return $validator->validate($path, $siteRoot, $allowWeb);
    }
}
