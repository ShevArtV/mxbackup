<?php

namespace MxBackup\Core\Storage;

/**
 * Имя архива: кто его создал, когда и полон ли он.
 *
 * По имени ротация отличает копии одного профиля от копий другого, поэтому
 * сборка и разбор имени живут в одном месте.
 */
final class ArchiveName
{
    const PARTIAL = '-partial';

    public static function base($profile, $timestamp)
    {
        return 'mxbackup-' . self::safe($profile) . '-' . gmdate('Ymd-His', (int) $timestamp);
    }

    public static function safe($profile)
    {
        return trim((string) preg_replace('/[^a-z0-9_-]+/i', '-', (string) $profile), '-') ?: 'backup';
    }

    public static function belongsTo($name, $profile)
    {
        return (bool) preg_match(
            '/^mxbackup-' . preg_quote(self::safe($profile), '/')
            . '-\d{8}-\d{6}(?:-[0-9a-f]{6})?(?:' . self::PARTIAL . ')?\.(?:zip|tar\.gz)$/',
            (string) $name
        );
    }

    public static function isPartial($name)
    {
        return (bool) preg_match('/' . self::PARTIAL . '\.(?:zip|tar\.gz)$/', (string) $name);
    }
}
