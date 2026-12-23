<?php

namespace MxBackup\Tests;

use MxBackup\Core\Report\PathShortener;
use MxBackup\Core\Storage\DirectoryGuard;
use MxBackup\Core\Storage\DiskSpace;
use MxBackup\Core\Storage\StoragePathResolver;
use MxBackup\Core\Storage\WebRoot;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Где лежат архивы, хватит ли места и что видно в сообщениях. */
final class StoragePlacementTest extends TestCase
{
    private $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/mxb-place-' . bin2hex(random_bytes(5));
        mkdir($this->base . '/www/shop', 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testWebRootOfSiteInSubfolder()
    {
        self::assertSame('/var/www', WebRoot::detect('/var/www/shop', '/shop/'));
        self::assertSame('/var/www/shop', WebRoot::detect('/var/www/shop', '/'));
        self::assertSame('/srv/app', WebRoot::detect('/srv/app', '/shop/'));
        self::assertTrue(WebRoot::contains('/var/www', '/var/www/backups'));
        self::assertFalse(WebRoot::contains('/var/www', '/var/www2/backups'));
    }

    public function testDefaultStorageIsOutsideWebRootAndGuarded()
    {
        $config = ['storage_path' => '', 'web_root' => $this->base . '/www'];
        $path = (new StoragePathResolver())->resolve($config, $this->base . '/www/shop');

        self::assertSame($this->base . '/backups', $path);
        self::assertStringContainsString('denied', file_get_contents($path . '/.htaccess'));
        self::assertFileExists($path . '/index.html');
    }

    public function testExistingDefaultStorageIsKept()
    {
        mkdir($this->base . '/www/backups', 0700);
        $config = ['storage_path' => '', 'web_root' => $this->base . '/www'];

        self::assertSame(
            $this->base . '/www/backups',
            (new StoragePathResolver())->resolve($config, $this->base . '/www/shop')
        );
    }

    public function testGuardNeverClosesTheSite()
    {
        (new DirectoryGuard())->protect($this->base . '/www', [$this->base . '/www/shop']);
        self::assertFileDoesNotExist($this->base . '/www/.htaccess');

        touch($this->base . '/www/index.php');
        (new DirectoryGuard())->protect($this->base . '/www');
        self::assertFileDoesNotExist($this->base . '/www/.htaccess');
    }

    public function testRunStopsWhenIncompressibleFilesDoNotFit()
    {
        $files = [['relative' => 'a.jpg', 'size' => 600], ['relative' => 'b.txt', 'size' => 5000]];
        (new DiskSpace(static function () { return 600; }))->assertFits('/x', $files);
        (new DiskSpace(static function () { return false; }))->assertFits('/x', $files);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Недостаточно места');
        (new DiskSpace(static function () { return 599; }))->assertFits('/x', $files);
    }

    public function testServerPathsAreShortened()
    {
        $paths = new PathShortener('/home/u/site/', '/home/u/backups', '/home/u/private/core/');

        self::assertSame(
            ['a' => ['Нет assets/x.jpg'], 'b' => '[хранилище]/a.zip', 'c' => 'core/config/x', 'd' => 5],
            $paths->apply(['a' => ['Нет /home/u/site/assets/x.jpg'], 'b' => '/home/u/backups/a.zip', 'c' => '/home/u/private/core/config/x', 'd' => 5])
        );
    }
}
