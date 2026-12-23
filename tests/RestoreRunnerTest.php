<?php

namespace MxBackup\Tests;

use MxBackup\Core\Archive\ArchiveWriter;
use MxBackup\Core\Config\ConfigResolver;
use MxBackup\Core\Config\Defaults;
use MxBackup\Core\RestoreRunner;
use MxBackup\Tests\Fake\FakeDatabase;
use MxBackup\Tests\Fake\FakePlatform;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class RestoreRunnerTest extends TestCase
{
    public function testRestoresFilesAndDatabaseAfterSafetyBackup()
    {
        if (!class_exists('ZipArchive')) self::markTestSkipped('ext-zip missing');
        $base = sys_get_temp_dir() . '/mxb-restore-' . bin2hex(random_bytes(5));
        $site = $base . '/site';
        $storage = $base . '/backups';
        $payload = $base . '/payload';
        mkdir($site, 0700, true); mkdir($storage, 0700); mkdir($payload, 0700);
        file_put_contents($site . '/current.txt', 'current');
        file_put_contents($payload . '/index.php', 'restored');
        $sql = "SET NAMES utf8mb4;\nCREATE TABLE `restored` (`id` int);\nINSERT INTO `restored` (`id`) VALUES (7);\nSET FOREIGN_KEY_CHECKS=1;\n";
        file_put_contents($payload . '/database.sql', $sql);
        file_put_contents($payload . '/manifest.json', json_encode([
            'schema' => 1, 'mxbackup_version' => '1.1.0-beta', 'modx_version' => '2.8.8-pl',
            'profile' => 'prod', 'mode' => 'prod', 'status' => 'payload_ready',
            'payload_checksums' => ['database.sql' => hash('sha256', $sql)],
        ]));
        $archive = $storage . '/source.zip';
        $password = method_exists('ZipArchive', 'setEncryptionName') && defined('ZipArchive::EM_AES_256')
            ? 'restore-runner-secret'
            : null;
        (new ArchiveWriter())->write($archive, 'zip', [[
            'absolute' => $payload . '/index.php', 'relative' => 'index.php', 'size' => 8,
        ]], $payload . '/database.sql', $payload . '/manifest.json', $password);

        $database = new FakeDatabase([]);
        $database->onSelect = static function ($sql) use ($database) {
            return strpos($sql, 'SELECT TRIGGER_NAME AS name FROM') === 0 && !$database->restoredStatements
                ? [['name' => 'on_add']]
                : [];
        };
        $platform = new FakePlatform($site, $database);
        $config = (new ConfigResolver())->resolve(Defaults::values(), [], [], [
            'storage_path' => $storage, 'format' => 'zip', 'profile' => 'prod',
        ], []);
        $runner = new RestoreRunner($platform);
        $preflight = $runner->preflight($archive, $password);
        try {
            $runner->restore($config, $archive, 'all', 'wrong-token', $password);
            self::fail('Wrong confirmation must prevent restore');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('код подтверждения', $e->getMessage());
            self::assertSame([], glob($storage . '/mxbackup-pre-restore-*') ?: []);
        }
        $result = $runner->restore($config, $archive, 'all', $preflight['confirmation'], $password);

        self::assertTrue($result->isSuccess());
        self::assertSame('restored', file_get_contents($site . '/index.php'));
        self::assertSame('current', file_get_contents($site . '/current.txt'));
        self::assertCount(3, $database->restoredStatements);
        // Триггер был в базе, а в архиве его нет: об этом сказано вслух.
        self::assertStringContainsString('on_add', implode(' ', $result->getReport()['warnings']));
        $safety = $result->getReport()['stats']['safety_backup'];
        self::assertFileExists($storage . '/' . $safety);
        self::assertStringContainsString('mxbackup-pre-restore-', basename($safety));
        self::assertSame('restore', $result->getReport()['stats']['operation']);
        self::assertStringNotContainsString('restore-runner-secret', json_encode($result->getReport()));
        self::assertSame('restore', $platform->runs->records[1]['report_json']['stats']['operation']);
        // Соединение поддерживается перед каждым походом в базу после долгой
        // стадии: страховочная копия, импорт дампа и запись истории.
        self::assertGreaterThanOrEqual(3, $database->keepAliveCalls);

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        @rmdir($base);
    }

    /**
     * Сбой посреди импорта возвращает сайт к страховочной копии и не удаляет
     * архив, из которого восстанавливали.
     */
    public function testFailedRestoreReturnsSiteToPreviousState()
    {
        $base = sys_get_temp_dir() . '/mxb-rollback-' . bin2hex(random_bytes(5));
        $site = $base . '/site';
        $storage = $base . '/backups';
        mkdir($site, 0700, true); mkdir($storage, 0700); mkdir($base . '/p', 0700);
        file_put_contents($site . '/index.php', 'current');
        file_put_contents($base . '/p/index.php', 'restored');
        $sql = "SET NAMES utf8mb4;\nCREATE TABLE `incoming` (`id` int);\nSET FOREIGN_KEY_CHECKS=1;\n";
        file_put_contents($base . '/p/database.sql', $sql);
        file_put_contents($base . '/p/manifest.json', json_encode([
            'schema' => 1, 'mxbackup_version' => '1.9.1-rc', 'status' => 'payload_ready', 'modx_version' => '2.8.8-pl', 'profile' => 'pre-restore', 'mode' => 'prod',
            'payload_checksums' => ['database.sql' => hash('sha256', $sql)],
        ]));
        $archive = $storage . '/mxbackup-pre-restore-20200101-000000.tar.gz';
        (new ArchiveWriter())->write($archive, 'tar.gz', [[
            'absolute' => $base . '/p/index.php', 'relative' => 'index.php', 'size' => 8,
        ]], $base . '/p/database.sql', $base . '/p/manifest.json');
        touch($archive, time() - 900 * 86400);

        $database = new FakeDatabase(['modx_live' => [['id' => 5]]]);
        $database->onStatement = static function ($sql) {
            if (strpos($sql, '`incoming`') !== false) throw new \RuntimeException('сбой сервера базы');
        };
        $config = (new ConfigResolver())->resolve(Defaults::values(), [], [], [
            'storage_path' => $storage, 'format' => 'tar.gz', 'profile' => 'prod',
            'retention' => ['days' => 1, 'count' => 1],
        ], []);
        $runner = new RestoreRunner(new FakePlatform($site, $database));
        try {
            $runner->restore($config, $archive, 'all', $runner->preflight($archive)['confirmation']);
            self::fail('Сбой импорта должен дойти до вызывающего.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('сбой сервера базы', $e->getMessage());
            self::assertStringContainsString('возвращён к состоянию до восстановления', $e->getMessage());
        }
        self::assertSame('current', file_get_contents($site . '/index.php'));
        self::assertStringContainsString('modx_live', implode("\n", $database->restoredStatements));
        self::assertFileExists($archive);

        exec('rm -rf ' . escapeshellarg($base));
    }
}
