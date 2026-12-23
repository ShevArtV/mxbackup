<?php

namespace MxBackup\Core\Storage;

use MxBackup\Core\Contract\RemoteStorageInterface;
use MxBackup\Core\Progress\ProgressInterface;
use RuntimeException;

/**
 * Доставка архива в удалённое хранилище: выгрузить и убедиться, что доехал.
 *
 * Успешный ответ на запись сам по себе доставку не доказывает, поэтому после
 * выгрузки размер и контрольная сумма запрашиваются у хранилища отдельно.
 */
final class RemoteDelivery
{
    private $storage;

    public function __construct(RemoteStorageInterface $storage)
    {
        $this->storage = $storage;
    }

    /**
     * @param array<string, string> $metadata Метки объекта, sha256 обязателен.
     * @return array{location: string, confirmed_by: string}
     */
    public function deliver($archivePath, array $metadata, callable $checkpoint, ProgressInterface $progress)
    {
        clearstatcache(true, $archivePath);
        $size = (int) filesize($archivePath);
        $name = basename($archivePath);
        $location = $this->storage->upload($archivePath, $name, $metadata, $checkpoint, $progress);

        $stored = $this->storage->stat($name);
        if ($stored === null) {
            throw new RuntimeException('хранилище приняло архив, но объекта в нём нет');
        }
        if ((int) $stored['size'] !== $size) {
            throw new RuntimeException('размер в хранилище ' . $stored['size'] . ' байт вместо ' . $size);
        }
        $checksum = strtolower((string) $stored['sha256']);
        if ($checksum !== '' && !hash_equals(strtolower((string) $metadata['sha256']), $checksum)) {
            throw new RuntimeException('контрольная сумма в хранилище не совпала');
        }

        return ['location' => $location, 'confirmed_by' => $checksum === '' ? 'size' : 'size+sha256'];
    }
}
