<?php

namespace MxBackup\Core\Storage;

use MxBackup\Core\Contract\RemoteStorageInterface;

/**
 * Ротация архивов одного профиля в удалённом хранилище.
 *
 * Правило то же, что на диске. Отличие одно: ошибка удаления прогон не роняет —
 * архив уже создан и выгружен, а неубранный старый файл это счёт за хранение,
 * а не потеря данных.
 */
final class RemoteRetentionPolicy
{
    /**
     * @param string[] $protected
     * @return array{deleted: array<int, string>, errors: array<int, string>}
     */
    public function cleanup(RemoteStorageInterface $storage, $profile, $days, $count, $now = null, array $protected = [], $onlyPartial = false)
    {
        $deleted = [];
        $errors = [];
        if ($days <= 0 && $count <= 0) {
            return ['deleted' => $deleted, 'errors' => $errors];
        }

        try {
            $archives = $storage->listArchives();
        } catch (\Throwable $e) {
            return ['deleted' => $deleted, 'errors' => ['список архивов не получен: ' . $e->getMessage()]];
        }

        $expired = (new RotationRule())->select($archives, $profile, $days, $count, $now ?: time(), $protected, $onlyPartial);
        foreach ($expired as $name) {
            try {
                $storage->delete($name);
                $deleted[] = $name;
            } catch (\Throwable $e) {
                $errors[] = $name . ': ' . $e->getMessage();
            }
        }

        return ['deleted' => $deleted, 'errors' => $errors];
    }
}
