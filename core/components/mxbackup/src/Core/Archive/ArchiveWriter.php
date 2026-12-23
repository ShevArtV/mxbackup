<?php

namespace MxBackup\Core\Archive;

use MxBackup\Core\Progress\NullProgress;
use MxBackup\Core\Progress\ProgressInterface;
use RuntimeException;
use ZipArchive;

final class ArchiveWriter
{
    const ATTEMPTS = 3;

    /** @return PackReport */
    public function write($path, $format, iterable $files, $sqlPath, $manifestPath, $password = null, ?callable $checkpoint = null, ?ProgressInterface $progress = null)
    {
        $progress = $progress ?: new NullProgress();
        if ($format === 'zip') {
            return $this->writeZip($path, $files, $sqlPath, $manifestPath, $password, $checkpoint, $progress);
        }
        if ($format === 'tar.gz') {
            if ($password !== null && $password !== '') {
                throw new RuntimeException('Шифрование доступно только для ZIP.');
            }
            return (new TarGzStreamWriter())->write($path, $files, $sqlPath, $manifestPath, $checkpoint, $progress);
        }
        throw new RuntimeException('Неподдерживаемый формат архива: ' . $format);
    }

    private function writeZip($path, iterable $files, $sqlPath, $manifestPath, $password, ?callable $checkpoint = null, ?ProgressInterface $progress = null)
    {
        $progress = $progress ?: new NullProgress();
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Для ZIP требуется расширение ext-zip.');
        }
        $encrypted = $password !== null && $password !== '';
        if ($encrypted && (!method_exists('ZipArchive', 'setEncryptionName') || !defined('ZipArchive::EM_AES_256'))) {
            throw new RuntimeException('Текущая сборка ext-zip не поддерживает AES-256.');
        }
        $report = new PackReport();
        $list = [];
        foreach ($files as $file) {
            $list['site/' . $file['relative']] = $file['absolute'];
        }
        $snapshots = dirname($sqlPath) . DIRECTORY_SEPARATOR . 'snapshot';
        // ZipArchive читает файлы только при закрытии и прерывается на первом
        // исчезнувшем или изменившемся. Такие файлы копируются во временный
        // каталог, и архив собирается заново уже с неподвижных копий.
        for ($attempt = 1; ; $attempt++) {
            $stats = [];
            $error = $this->packZip($path, $list, $sqlPath, $manifestPath, $password, $stats, $report, $checkpoint, $progress);
            $moved = $this->findChanged($list, $stats, $report);
            if ($error === null) {
                break;
            }
            @unlink($path);
            if (!$moved || $attempt >= self::ATTEMPTS) {
                throw new RuntimeException('Не удалось завершить ZIP: ' . $error);
            }
            foreach ($moved as $entry) {
                $this->snapshot($list, $entry, $snapshots, $report);
            }
        }
        foreach ($stats as $entry => $stat) {
            $report->added($entry, $stat['size']);
        }
        if ($encrypted) {
            $progress->advance(0, 'проверка шифрования');
            $this->verifyZipEncryption($path, $password);
        }
        $this->readSizes($path, $report);
        return $report;
    }

    /**
     * @param array<string, string> $list
     * @param array<string, array>  $stats Состояние файлов на момент добавления.
     * @return string|null Текст ошибки закрытия.
     */
    private function packZip($path, array &$list, $sqlPath, $manifestPath, $password, array &$stats, PackReport $report, ?callable $checkpoint = null, ?ProgressInterface $progress = null)
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Не удалось создать ZIP.');
        }
        try {
            foreach ($list as $entry => $source) {
                if ($checkpoint) $checkpoint();
                clearstatcache(true, $source);
                $stat = @stat($source);
                if ($stat === false || !is_readable($source)) {
                    $stat === false && !file_exists($source) ? $report->missing($entry) : $report->unreadable($entry);
                    unset($list[$entry]);
                    continue;
                }
                $stats[$entry] = $stat;
                $this->addZipFile($zip, $source, $entry, $password);
                $progress->advance(1, substr($entry, 5));
            }
            if ($checkpoint) $checkpoint();
            foreach (['database.sql' => $sqlPath, 'mxbackup-manifest.json' => $manifestPath] as $entry => $source) {
                $stat = stat($source);
                if ($stat === false) {
                    throw new RuntimeException('Не удалось прочитать ' . $entry . '.');
                }
                $stats[$entry] = $stat;
                $this->addZipFile($zip, $source, $entry, $password);
                $progress->advance(1, $entry);
            }
            // Дальше ZipArchive пишет всё, что копил в памяти: на больших
            // наборах это минуты без единого события, и без явной отметки
            // выглядит как зависший счётчик на последнем файле.
            $progress->advance(0, 'запись архива на диск');
        } catch (\Throwable $e) {
            $zip->unchangeAll();
            @$zip->close();
            @unlink($path);
            throw $e;
        }
        if (!@$zip->close()) {
            return $zip->getStatusString() ?: 'ошибка записи';
        }
        if ($checkpoint) {
            try {
                $checkpoint();
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }
        }
        return null;
    }

    /** @return string[] Элементы, чьи файлы изменились после добавления. */
    private function findChanged(array $list, array $stats, PackReport $report)
    {
        $changed = [];
        foreach ($list as $entry => $source) {
            clearstatcache(true, $source);
            $now = @stat($source);
            $was = $stats[$entry];
            if ($now === false || !is_readable($source) || $now['size'] !== $was['size'] || $now['mtime'] !== $was['mtime']) {
                $report->changed($entry);
                $changed[] = $entry;
            }
        }
        return $changed;
    }

    private function snapshot(array &$list, $entry, $directory, PackReport $report)
    {
        if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог для изменившихся файлов.');
        }
        $source = $list[$entry];
        $target = $directory . DIRECTORY_SEPARATOR . sha1($entry);
        $mode = @fileperms($source);
        if (!@copy($source, $target)) {
            if (file_exists($source)) {
                throw new RuntimeException('Не удалось скопировать изменившийся файл: ' . $entry);
            }
            $report->missing($entry);
            unset($list[$entry]);
            return;
        }
        @chmod($target, $mode === false ? 0644 : ($mode & 0777) | 0400);
        $list[$entry] = $target;
    }

    /** Размеры берутся из самого архива: файл мог вырасти уже при записи. */
    private function readSizes($path, PackReport $report)
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Не удалось прочитать готовый ZIP.');
        }
        foreach (array_keys($report->getEntries()) as $entry) {
            $stat = $zip->statName((string) $entry);
            if ($stat) {
                $report->added($entry, $stat['size']);
            }
        }
        $zip->close();
    }

    private function addZipFile(ZipArchive $zip, $source, $entry, $password)
    {
        if (!$zip->addFile($source, $entry)) {
            throw new RuntimeException('Не удалось добавить в ZIP: ' . $entry);
        }
        if (method_exists($zip, 'setExternalAttributesName')) {
            $mode = @fileperms($source);
            $mode = $mode === false ? 0644 : ($mode & 0777);
            $zip->setExternalAttributesName($entry, defined('ZipArchive::OPSYS_UNIX') ? ZipArchive::OPSYS_UNIX : 3, (0100000 | $mode) << 16);
        }
        if ($password !== null && $password !== ''
            && !$zip->setEncryptionName($entry, ZipArchive::EM_AES_256, $password)) {
            throw new RuntimeException('Не удалось зашифровать элемент ZIP: ' . $entry);
        }
    }

    private function verifyZipEncryption($path, $password)
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            @unlink($path);
            throw new RuntimeException('Не удалось проверить зашифрованный ZIP.');
        }
        $withoutPassword = $zip->getFromName('mxbackup-manifest.json');
        $zip->setPassword($password);
        $withPassword = $zip->getFromName('mxbackup-manifest.json');
        $zip->close();
        if ($withoutPassword !== false || $withPassword === false) {
            @unlink($path);
            throw new RuntimeException('Проверка AES-256 шифрования ZIP не пройдена.');
        }
    }

}
