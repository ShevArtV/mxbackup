<?php

namespace MxBackup\Core\Report;

/**
 * Убирает из сообщений расположение сайта на сервере: файлы сайта называются
 * относительно его корня, архивы — относительно каталога хранения.
 */
final class PathShortener
{
    private $map = [];

    public function __construct($siteRoot, $storagePath = '', $corePath = '')
    {
        $this->add($storagePath, '[хранилище]', false);
        $this->add($siteRoot, '[сайт]', true);
        $this->add($corePath, 'core', false);
        uksort($this->map, static function ($a, $b) {
            return strlen($b) - strlen($a);
        });
    }

    /** @return mixed Та же структура с сокращёнными путями в строках. */
    public function apply($value)
    {
        if (is_array($value)) {
            return array_map([$this, 'apply'], $value);
        }

        return is_string($value) ? strtr($value, $this->map) : $value;
    }

    private function add($path, $label, $dropPrefix)
    {
        $path = rtrim((string) $path, DIRECTORY_SEPARATOR);
        foreach (array_unique([$path, (string) realpath($path)]) as $variant) {
            if (strlen($variant) < 2 || isset($this->map[$variant])) {
                continue;
            }
            $this->map[$variant] = $label;
            $this->map[$variant . DIRECTORY_SEPARATOR] = $dropPrefix ? '' : $label . DIRECTORY_SEPARATOR;
        }
    }
}
