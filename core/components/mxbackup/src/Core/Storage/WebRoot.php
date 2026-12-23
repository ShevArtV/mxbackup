<?php

namespace MxBackup\Core\Storage;

/**
 * Корень веб-сервера. Сайт в подпапке (`base_url` = `/shop/`) лежит глубже
 * корня, и каталог рядом с сайтом всё ещё отдаётся наружу.
 */
final class WebRoot
{
    public static function detect($siteRoot, $baseUrl)
    {
        $siteRoot = rtrim((string) $siteRoot, DIRECTORY_SEPARATOR);
        $suffix = trim((string) parse_url((string) $baseUrl, PHP_URL_PATH), '/');
        if ($suffix === '') {
            return $siteRoot;
        }
        $suffix = DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $suffix);
        $root = substr($siteRoot, 0, -strlen($suffix));

        // Адрес не повторяет каталоги (alias) — где корень, неизвестно.
        return $root !== '' && $root . $suffix === $siteRoot ? $root : $siteRoot;
    }

    public static function contains($root, $path)
    {
        return strpos(
            rtrim((string) $path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR,
            rtrim((string) $root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        ) === 0;
    }
}
