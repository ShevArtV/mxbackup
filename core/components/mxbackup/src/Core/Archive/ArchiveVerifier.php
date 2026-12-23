<?php

namespace MxBackup\Core\Archive;

use MxBackup\Core\Control\BackupCancelledException;
use MxBackup\Core\Progress\NullProgress;
use MxBackup\Core\Progress\ProgressInterface;
use RuntimeException;
use ZipArchive;

/**
 * Полное чтение готового архива до того, как прогон объявит копию готовой:
 * каждый элемент на месте, нужного размера, контрольные суммы сходятся.
 */
final class ArchiveVerifier
{
    /**
     * @param array<string, int> $expected Имя элемента => размер.
     */
    public function verify($path, $format, array $expected, $databaseChecksum, $password = null, ?callable $checkpoint = null, ?ProgressInterface $progress = null)
    {
        $progress = $progress ?: new NullProgress();
        $checkpoint = $checkpoint ?: static function () {
        };
        list($found, $actual) = $format === 'zip'
            ? $this->readZip($path, $password, $checkpoint, $progress)
            : $this->readTar($path, $checkpoint, $progress);
        foreach ($expected as $name => $size) {
            if (!array_key_exists($name, $found)) {
                throw new RuntimeException('Проверка архива не пройдена: нет элемента ' . $name);
            }
            if ($found[$name] !== $size) {
                throw new RuntimeException('Проверка архива не пройдена: размер элемента ' . $name . ' не совпадает.');
            }
        }
        if (count($found) !== count($expected)) {
            throw new RuntimeException('Проверка архива не пройдена: число элементов не совпадает.');
        }
        if ($actual === null || !hash_equals((string) $databaseChecksum, $actual)) {
            throw new RuntimeException('Проверка архива не пройдена: контрольная сумма database.sql не совпадает.');
        }
    }

    private function readTar($path, callable $checkpoint, ProgressInterface $progress)
    {
        $reader = new TarReader($path);
        $found = [];
        $checksum = null;
        try {
            while (($entry = $reader->next()) !== null) {
                $hash = $entry['name'] === 'database.sql' ? hash_init('sha256') : null;
                $size = 0;
                while (($chunk = $reader->read()) !== '') {
                    $size += strlen($chunk);
                    if ($hash) {
                        hash_update($hash, $chunk);
                    }
                    $checkpoint();
                }
                if ($hash) {
                    $checksum = hash_final($hash);
                }
                $found[$entry['name']] = $size;
                $progress->advance(1, $entry['name']);
            }
        } catch (BackupCancelledException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new RuntimeException('Проверка архива не пройдена: ' . $e->getMessage(), 0, $e);
        } finally {
            $reader->close();
        }
        return [$found, $checksum];
    }

    private function readZip($path, $password, callable $checkpoint, ProgressInterface $progress)
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Проверка архива не пройдена: ZIP не открывается.');
        }
        $reader = new ZipEntryReader($zip, $path, $password);
        $found = [];
        $checksum = null;
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $name = $stat ? (string) $stat['name'] : '';
                $crc = hash_init('crc32b');
                $hash = $name === 'database.sql' ? hash_init('sha256') : null;
                $size = $reader->read($index, static function ($chunk) use ($crc, $hash, $checkpoint) {
                    hash_update($crc, $chunk);
                    if ($hash) {
                        hash_update($hash, $chunk);
                    }
                    $checkpoint();
                });
                // У AES-элементов CRC в заголовке нулевой: их целостность
                // проверяет HMAC внутри libzip, и ошибка видна по размеру.
                $expected = (int) $stat['crc'] & 0xffffffff;
                if ($expected !== 0 && $expected !== (int) hexdec(hash_final($crc))) {
                    throw new RuntimeException('элемент повреждён: ' . $name);
                }
                if ($hash) {
                    $checksum = hash_final($hash);
                }
                $found[$name] = $size;
                $progress->advance(1, $name);
            }
        } catch (BackupCancelledException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new RuntimeException('Проверка архива не пройдена: ' . $e->getMessage(), 0, $e);
        } finally {
            $zip->close();
        }
        return [$found, $checksum];
    }
}
