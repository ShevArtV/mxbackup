<?php

namespace MxBackup\Core\Archive;

/**
 * Что произошло с файлами за время упаковки.
 *
 * Сайт живой: пока архив пишется, файлы дописываются, исчезают и меняют права.
 * Копия от этого обязана остаться читаемой, а прогон — назвать такие файлы.
 */
final class PackReport
{
    /** @var array<string, int> Имя элемента => размер в архиве. */
    private $entries = [];
    /** @var array<string, true> Изменился при чтении, содержимое в архиве целое. */
    private $changed = [];
    /** @var array<string, true> Удалён с сайта до того, как дошла очередь. */
    private $missing = [];
    /** @var array<string, true> Есть на сайте, но в архив не попал. */
    private $unreadable = [];

    public function added($entry, $size)
    {
        $this->entries[$entry] = (int) $size;
    }

    public function changed($entry)
    {
        $this->changed[$this->label($entry)] = true;
    }

    public function missing($entry)
    {
        $this->missing[$this->label($entry)] = true;
    }

    public function unreadable($entry)
    {
        $this->unreadable[$this->label($entry)] = true;
    }

    public function getEntries() { return $this->entries; }
    public function getChanged() { return array_map('strval', array_keys($this->changed)); }
    public function getMissing() { return array_map('strval', array_keys($this->missing)); }
    public function getUnreadable() { return array_map('strval', array_keys($this->unreadable)); }

    private function label($entry)
    {
        return strpos($entry, 'site/') === 0 ? substr($entry, 5) : $entry;
    }
}
