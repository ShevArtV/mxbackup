<?php

namespace MxBackup\Tests;

use MxBackup\Core\Storage\RetentionPolicy;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyTest extends TestCase
{
    private $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mxbackup-retention-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
    }

    public function testAgeNeverRemovesTheProtectedNewestCopies()
    {
        $now = 1785000000;
        $this->archive('mxbackup-prod-20260101-000001.tar.gz', $now - 100 * 86400);
        $this->archive('mxbackup-prod-20260101-000002.tar.gz', $now - 200 * 86400);
        $this->archive('mxbackup-prod-20260101-000003.tar.gz', $now - 300 * 86400);

        $deleted = (new RetentionPolicy())->cleanup($this->directory, 'prod', 30, 2, $now);

        self::assertSame(['mxbackup-prod-20260101-000003.tar.gz'], $this->remainingNames($deleted));
        self::assertSame(
            ['mxbackup-prod-20260101-000001.tar.gz', 'mxbackup-prod-20260101-000002.tar.gz'],
            $this->files(),
            'Остановившийся cron не должен приводить к пустому каталогу архивов.'
        );
    }

    public function testCountStillRemovesEverythingBeyondTheLimit()
    {
        $now = 1785000000;
        $this->archive('mxbackup-prod-20260101-000001.tar.gz', $now - 1 * 86400);
        $this->archive('mxbackup-prod-20260101-000002.tar.gz', $now - 2 * 86400);
        $this->archive('mxbackup-prod-20260101-000003.zip', $now - 3 * 86400);

        (new RetentionPolicy())->cleanup($this->directory, 'prod', 0, 1, $now);

        self::assertSame(['mxbackup-prod-20260101-000001.tar.gz'], $this->files());
    }

    public function testWithoutCountLimitAgeAloneCleansUp()
    {
        $now = 1785000000;
        $this->archive('mxbackup-prod-20260101-000001.tar.gz', $now - 10 * 86400);
        $this->archive('mxbackup-prod-20260101-000002.tar.gz', $now - 40 * 86400);

        (new RetentionPolicy())->cleanup($this->directory, 'prod', 30, 0, $now);

        self::assertSame(['mxbackup-prod-20260101-000001.tar.gz'], $this->files());
    }

    public function testForeignFilesAreNeverTouched()
    {
        $now = 1785000000;
        $this->archive('mxbackup-prod-20260101-000001.tar.gz', $now - 400 * 86400);
        $this->archive('mxbackup-prod-20260101-000002.tar.gz', $now - 500 * 86400);
        $this->archive('mxbackup-prod-eu-20260101-000001.tar.gz', $now - 500 * 86400);
        $this->archive('mxbackup-dev-20260101-000001.zip', $now - 500 * 86400);
        $this->archive('database-dump.sql', $now - 400 * 86400);

        (new RetentionPolicy())->cleanup($this->directory, 'prod', 30, 0, $now);

        self::assertSame([
            'database-dump.sql',
            'mxbackup-dev-20260101-000001.zip',
            'mxbackup-prod-20260101-000001.tar.gz',
            'mxbackup-prod-eu-20260101-000001.tar.gz',
        ], $this->files());
    }

    public function testPartialCopiesNeverPushOutTheLastFullOne()
    {
        $now = 1785000000;
        $this->archive('mxbackup-prod-20260101-000001.zip', $now - 90 * 86400);
        foreach ([2, 3, 4] as $day) {
            $this->archive('mxbackup-prod-20260101-00000' . $day . '-partial.zip', $now - (10 - $day) * 86400);
        }

        (new RetentionPolicy())->cleanup($this->directory, 'prod', 30, 1, $now);

        self::assertSame(
            ['mxbackup-prod-20260101-000001.zip', 'mxbackup-prod-20260101-000004-partial.zip'],
            $this->files()
        );
    }

    public function testPartialRunLeavesFullCopiesAloneAndProtectedNamesSurvive()
    {
        $now = 1785000000;
        foreach ([1, 2, 3] as $n) {
            $this->archive('mxbackup-prod-20260101-00000' . $n . '.zip', $now - (10 - $n) * 86400);
        }
        $policy = new RetentionPolicy();
        self::assertSame([], $policy->cleanup($this->directory, 'prod', 1, 1, $now, [], true));
        $policy->cleanup($this->directory, 'prod', 1, 1, $now, ['/other/mxbackup-prod-20260101-000001.zip']);
        self::assertSame(['mxbackup-prod-20260101-000001.zip', 'mxbackup-prod-20260101-000003.zip'], $this->files());
    }

    private function archive($name, $mtime)
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, 'x');
        touch($path, $mtime);
    }

    private function files()
    {
        $names = array_map('basename', glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: []);
        sort($names, SORT_STRING);
        return $names;
    }

    private function remainingNames(array $deleted)
    {
        return array_map('basename', $deleted);
    }
}
