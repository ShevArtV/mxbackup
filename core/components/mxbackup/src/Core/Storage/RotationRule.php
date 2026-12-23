<?php

namespace MxBackup\Core\Storage;

/**
 * Какие архивы профиля пора удалить — общее правило для диска и хранилища.
 *
 * Полные и неполные копии считаются раздельно: иначе несколько неполных подряд
 * вытеснили бы последнюю целую. Свежие $count копий не удаляются и по возрасту,
 * а последняя полная копия не удаляется никогда.
 */
final class RotationRule
{
    /**
     * @param array<int, array{name: string, modified: int}> $archives
     * @param string[] $protected Имена, которые нельзя трогать.
     * @param bool $onlyPartial Новая копия неполная: полные не трогаем.
     * @return string[]
     */
    public function select(array $archives, $profile, $days, $count, $now, array $protected = [], $onlyPartial = false)
    {
        $groups = ['full' => [], 'partial' => []];
        foreach ($archives as $archive) {
            if (ArchiveName::belongsTo($archive['name'], $profile)) {
                $groups[ArchiveName::isPartial($archive['name']) ? 'partial' : 'full'][] = $archive;
            }
        }
        if ($onlyPartial) {
            $groups['full'] = [];
        }

        $count = max(0, (int) $count);
        $cutoff = $days > 0 ? (int) $now - (int) $days * 86400 : 0;
        $expired = [];
        foreach ($groups as $group => $items) {
            usort($items, static function (array $a, array $b) {
                return [$b['modified'], $b['name']] <=> [$a['modified'], $a['name']];
            });
            $keep = $group === 'full' ? max(1, $count) : $count;
            foreach ($items as $index => $item) {
                if ($index < $keep || in_array($item['name'], $protected, true)) {
                    continue;
                }
                if ($count > 0 || ($cutoff > 0 && $item['modified'] < $cutoff)) {
                    $expired[] = $item['name'];
                }
            }
        }

        return $expired;
    }
}
