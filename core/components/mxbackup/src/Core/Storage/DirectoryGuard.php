<?php

namespace MxBackup\Core\Storage;

/**
 * Файлы-заглушки в служебных каталогах пакета: если каталог окажется виден
 * веб-серверу, Apache откажет в доступе, прочие не покажут список файлов.
 */
final class DirectoryGuard
{
    const HTACCESS = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";

    /**
     * @param string[] $sites Каталоги сайта: если они внутри, заглушка закрыла бы сам сайт.
     */
    public function protect($directory, array $sites = [])
    {
        $directory = rtrim((string) $directory, DIRECTORY_SEPARATOR);
        foreach ($sites as $site) {
            if (WebRoot::contains($directory, $site)) {
                return;
            }
        }
        // Каталог, где уже живёт чей-то сайт, не закрываем.
        if (glob($directory . DIRECTORY_SEPARATOR . 'index.php')) {
            return;
        }
        foreach (['.htaccess' => self::HTACCESS, 'index.html' => ''] as $name => $content) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (!file_exists($path)) {
                @file_put_contents($path, $content);
            }
        }
    }
}
