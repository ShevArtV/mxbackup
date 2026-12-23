<?php

namespace MxBackup\Core\Restore;

use MxBackup\Core\Archive\TarReader;
use MxBackup\Core\Archive\ZipEntryReader;
use MxBackup\Core\Files\OutputFile;
use MxBackup\Core\Progress\NullProgress;
use MxBackup\Core\Progress\ProgressInterface;
use RuntimeException;
use ZipArchive;

final class ArchiveReader
{
    public function inspect($archivePath, $password = null)
    {
        $archivePath = $this->validateArchivePath($archivePath);
        $format = $this->detectFormat($archivePath);
        $entries = $format === 'zip'
            ? $this->inspectZip($archivePath, $password)
            : $this->inspectTar($archivePath);

        if (!isset($entries['mxbackup-manifest.json']) || !isset($entries['database.sql'])) {
            throw new RuntimeException('Архив не содержит manifest или database.sql.');
        }
        $siteFiles = 0;
        $siteBytes = 0;
        foreach ($entries as $name => $entry) {
            if (strpos($name, 'site/') === 0 && empty($entry['directory'])) {
                $siteFiles++;
                $siteBytes += (int)$entry['size'];
            }
        }
        $manifest = json_decode($entries['mxbackup-manifest.json']['content'], true);
        if (!is_array($manifest) || (int)(isset($manifest['schema']) ? $manifest['schema'] : 0) !== 1
            || empty($manifest['mxbackup_version']) || empty($manifest['modx_version'])
            || empty($manifest['profile']) || empty($manifest['mode'])
            || !isset($manifest['status']) || $manifest['status'] !== 'payload_ready') {
            throw new RuntimeException('Некорректный mxbackup-manifest.json.');
        }
        if (!isset($manifest['payload_checksums']['database.sql'])
            || !preg_match('/^[a-f0-9]{64}$/i', (string)$manifest['payload_checksums']['database.sql'])) {
            throw new RuntimeException('Manifest не содержит корректный checksum database.sql.');
        }

        $checksum = hash_file('sha256', $archivePath);
        if ($checksum === false) {
            throw new RuntimeException('Не удалось вычислить checksum архива.');
        }

        return [
            'archive_path' => $archivePath,
            'archive_name' => basename($archivePath),
            'archive_checksum' => $checksum,
            'confirmation' => substr($checksum, 0, 12),
            'format' => $format,
            'encrypted' => !empty($entries['mxbackup-manifest.json']['encrypted']),
            'manifest' => $manifest,
            'entries' => count($entries),
            'site_files' => $siteFiles,
            'site_bytes' => $siteBytes,
            'database_bytes' => (int)$entries['database.sql']['size'],
        ];
    }

    public function extract($archivePath, $workspace, $password = null, ?ProgressInterface $progress = null)
    {
        $progress = $progress ?: new NullProgress();
        $info = $this->inspect($archivePath, $password);
        $workspace = rtrim((string)$workspace, DIRECTORY_SEPARATOR);
        if (!is_dir($workspace) || !is_writable($workspace)) {
            throw new RuntimeException('Временный каталог восстановления недоступен.');
        }
        $required = (int)$info['site_bytes'] + (int)$info['database_bytes'];
        $free = @disk_free_space($workspace);
        if ($free !== false && $required > (int)($free * 0.9)) {
            throw new RuntimeException('Недостаточно места для безопасной распаковки архива.');
        }

        $progress->total((int) $info['entries']);
        if ($info['format'] === 'zip') {
            $this->extractZip($info['archive_path'], $workspace, $password, $progress);
        } else {
            $this->extractTar($info['archive_path'], $workspace, $progress);
        }
        $progress->advance(0, 'сверка checksum');
        $afterExtractionChecksum = hash_file('sha256', $info['archive_path']);
        if ($afterExtractionChecksum === false
            || !hash_equals($info['archive_checksum'], strtolower($afterExtractionChecksum))) {
            throw new RuntimeException('Архив изменился во время preflight; восстановление отменено.');
        }

        $databasePath = $workspace . DIRECTORY_SEPARATOR . 'database.sql';
        $manifestPath = $workspace . DIRECTORY_SEPARATOR . 'mxbackup-manifest.json';
        if (!is_file($databasePath) || !is_file($manifestPath)) {
            throw new RuntimeException('После распаковки отсутствует manifest или database.sql.');
        }
        $actual = hash_file('sha256', $databasePath);
        $expected = strtolower((string)$info['manifest']['payload_checksums']['database.sql']);
        if ($actual === false || !hash_equals($expected, strtolower($actual))) {
            throw new RuntimeException('Checksum database.sql не совпадает с manifest.');
        }

        $info['workspace'] = $workspace;
        $info['site_path'] = $workspace . DIRECTORY_SEPARATOR . 'site';
        $info['database_path'] = $databasePath;
        $info['manifest_path'] = $manifestPath;
        return $info;
    }

    private function inspectZip($archivePath, $password)
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Для восстановления ZIP требуется ext-zip.');
        }
        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw new RuntimeException('Не удалось открыть ZIP-архив.');
        }
        if ($password !== null && $password !== '') {
            $zip->setPassword((string)$password);
        }
        $entries = [];
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if (!$stat || !isset($stat['name'])) {
                    throw new RuntimeException('Не удалось прочитать элемент ZIP.');
                }
                $name = $this->validateEntryName($stat['name']);
                if (isset($entries[$name])) {
                    throw new RuntimeException('Повторяющийся путь в архиве: ' . $name);
                }
                $directory = substr($name, -1) === '/';
                if ($this->zipEntryIsLink($zip, $index)) {
                    throw new RuntimeException('Символические ссылки в архиве запрещены: ' . $name);
                }
                $entry = ['size' => isset($stat['size']) ? (int)$stat['size'] : 0, 'directory' => $directory];
                if ($name === 'mxbackup-manifest.json') {
                    $content = $zip->getFromIndex($index);
                    if ($content === false) {
                        throw new RuntimeException('Не удалось прочитать manifest: проверьте пароль архива.');
                    }
                    if (strlen($content) > 10485760) {
                        throw new RuntimeException('Manifest превышает допустимый размер.');
                    }
                    $entry['content'] = $content;
                    $entry['encrypted'] = $this->zipEntryIsEncrypted($zip, $index);
                }
                $entries[$name] = $entry;
            }
        } finally {
            $zip->close();
        }
        return $entries;
    }

    private function inspectTar($archivePath)
    {
        $reader = new TarReader($archivePath);
        $entries = [];
        try {
            while (($item = $reader->next()) !== null) {
                $name = $this->tarEntryName($item);
                $directory = $item['type'] === 'directory';
                $entry = ['size' => $directory ? 0 : $item['size'], 'directory' => $directory];
                if ($name === 'mxbackup-manifest.json') {
                    if ($entry['size'] > 10485760) {
                        throw new RuntimeException('Manifest превышает допустимый размер.');
                    }
                    $entry['content'] = $reader->readAll();
                    $entry['encrypted'] = false;
                }
                $entries[$name] = $entry;
            }
        } finally {
            $reader->close();
        }
        return $entries;
    }

    private function tarEntryName(array $item)
    {
        $name = $this->validateEntryName($item['name']);
        if ($item['type'] !== 'file' && $item['type'] !== 'directory') {
            throw new RuntimeException('Символические ссылки и особые файлы в архиве запрещены: ' . $name);
        }
        if (rtrim($name, '/') === 'site' && $item['type'] !== 'directory') {
            throw new RuntimeException('Элемент site в архиве должен быть каталогом.');
        }
        return $name;
    }

    private function extractZip($archivePath, $workspace, $password, ProgressInterface $progress)
    {
        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw new RuntimeException('Не удалось открыть ZIP-архив.');
        }
        $reader = new ZipEntryReader($zip, $archivePath, $password);
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $name = $this->validateEntryName($stat['name']);
                $target = $this->targetPath($workspace, $name);
                // В ZIP каталог — запись с завершающим слэшем, поэтому имя ровно
                // `site` означает файл на месте каталога сайта.
                if ($name === 'site') {
                    throw new RuntimeException('Элемент site в архиве должен быть каталогом.');
                }
                if (substr($name, -1) === '/') {
                    $this->ensureDirectory($target);
                    $progress->advance(1, $name);
                    continue;
                }
                $this->ensureDirectory(dirname($target));
                if (file_exists($target)) {
                    throw new RuntimeException('Повторяющийся путь в архиве: ' . $name);
                }
                $output = new OutputFile($target);
                try {
                    $reader->read($index, static function ($chunk) use ($output) {
                        $output->write($chunk);
                    });
                } catch (RuntimeException $e) {
                    throw new RuntimeException('Не удалось распаковать архив: ' . $e->getMessage() . '. Проверьте пароль и целостность файла.', 0, $e);
                } finally {
                    $output->close();
                }
                @chmod($target, $this->zipEntryMode($zip, $index));
                $progress->advance(1, $name);
            }
        } finally {
            $zip->close();
        }
    }

    private function extractTar($archivePath, $workspace, ProgressInterface $progress)
    {
        $reader = new TarReader($archivePath);
        try {
            while (($item = $reader->next()) !== null) {
                $name = $this->tarEntryName($item);
                $target = $this->targetPath($workspace, $name);
                if ($item['type'] === 'directory') {
                    $this->ensureDirectory($target);
                    $progress->advance(1, $name);
                    continue;
                }
                $this->ensureDirectory(dirname($target));
                // Повтор имени в tar законен: действует последняя запись.
                $output = new OutputFile($target);
                try {
                    while (($chunk = $reader->read()) !== '') {
                        $output->write($chunk);
                    }
                } finally {
                    $output->close();
                }
                @chmod($target, $item['mode'] | 0400);
                $progress->advance(1, $name);
            }
        } finally {
            $reader->close();
        }
    }

    private function validateArchivePath($archivePath)
    {
        $real = realpath((string)$archivePath);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new RuntimeException('Архив не существует или недоступен для чтения.');
        }
        return $real;
    }

    private function detectFormat($archivePath)
    {
        $lower = strtolower($archivePath);
        if (substr($lower, -4) === '.zip') return 'zip';
        if (substr($lower, -7) === '.tar.gz' || substr($lower, -4) === '.tgz') return 'tar.gz';
        throw new RuntimeException('Поддерживаются только ZIP и tar.gz архивы.');
    }

    private function validateEntryName($name)
    {
        $name = str_replace('\\', '/', (string)$name);
        if ($name === '' || strpos($name, "\0") !== false || $name[0] === '/' || preg_match('/^[a-z]:\//i', $name)) {
            throw new RuntimeException('Недопустимый путь в архиве.');
        }
        $parts = explode('/', rtrim($name, '/'));
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new RuntimeException('Недопустимый путь в архиве: ' . $name);
            }
        }
        if ($name !== 'database.sql' && $name !== 'mxbackup-manifest.json' && $name !== 'site' && strpos($name, 'site/') !== 0) {
            throw new RuntimeException('Неизвестный элемент в архиве mxBackup: ' . $name);
        }
        return $name;
    }

    private function targetPath($workspace, $entry)
    {
        return $workspace . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, rtrim($entry, '/'));
    }

    private function ensureDirectory($path)
    {
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Не удалось создать временный каталог: ' . $path);
        }
    }

    private function zipEntryIsLink(ZipArchive $zip, $index)
    {
        $opsys = 0;
        $attributes = 0;
        return method_exists($zip, 'getExternalAttributesIndex')
            && $zip->getExternalAttributesIndex($index, $opsys, $attributes)
            && (($attributes >> 16) & 0170000) === 0120000;
    }

    private function zipEntryMode(ZipArchive $zip, $index)
    {
        $opsys = 0;
        $attributes = 0;
        if (method_exists($zip, 'getExternalAttributesIndex')
            && $zip->getExternalAttributesIndex($index, $opsys, $attributes)) {
            $mode = ($attributes >> 16) & 0777;
            if ($mode) return $mode;
        }
        return 0644;
    }

    private function zipEntryIsEncrypted(ZipArchive $zip, $index)
    {
        if (method_exists($zip, 'getEncryptionName')) {
            $method = $zip->getEncryptionName($zip->getNameIndex($index));
            return $method !== false && (!defined('ZipArchive::EM_NONE') || $method !== ZipArchive::EM_NONE);
        }
        $stat = $zip->statIndex($index, defined('ZipArchive::FL_ENC_RAW') ? ZipArchive::FL_ENC_RAW : 0);
        return isset($stat['encryption_method']) && (int)$stat['encryption_method'] !== 0;
    }
}
