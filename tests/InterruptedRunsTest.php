<?php

namespace MxBackup\Tests;

use MxBackup\Core\Report\InterruptedRuns;
use MxBackup\Core\Storage\RunLock;
use MxBackup\Tests\Fake\FakeRuns;
use PHPUnit\Framework\TestCase;

final class InterruptedRunsTest extends TestCase
{
    private $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mxb-interrupted-' . bin2hex(random_bytes(5));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['.mxbackup.lock'] as $name) {
            @unlink($this->directory . '/' . $name);
        }
        @rmdir($this->directory);
    }

    public function testAbandonedRunIsClosedAndLiveOneIsNot()
    {
        $runs = new FakeRuns();
        $runs->records[7] = ['status' => 'running', 'storage_path' => $this->directory, 'startedon' => 1000];
        $lock = new RunLock();
        $lock->acquire($this->directory, 720);

        self::assertSame(0, (new InterruptedRuns($runs))->close(2000, 720));
        self::assertSame('running', $runs->records[7]['status']);

        $lock->release();
        self::assertSame(1, (new InterruptedRuns($runs))->close(2000, 720));
        self::assertSame('error', $runs->records[7]['status']);
        self::assertSame(InterruptedRuns::MESSAGE, $runs->records[7]['error']);
        self::assertSame(2000, $runs->records[7]['completedon']);
    }

    public function testRunInUnreachableDirectoryIsClosedOnlyAfterTtl()
    {
        $runs = new FakeRuns();
        $runs->records[1] = ['status' => 'running', 'storage_path' => '/nonexistent/backups', 'startedon' => 1000];

        self::assertSame(0, (new InterruptedRuns($runs))->close(1000 + 59 * 60, 60));
        self::assertSame(1, (new InterruptedRuns($runs))->close(1000 + 61 * 60, 60));
    }

    public function testOnlyRunsOfTheLockedDirectoryAreClosed()
    {
        $runs = new FakeRuns();
        $runs->records[1] = ['status' => 'cancelling', 'storage_path' => $this->directory . '/', 'startedon' => 1];
        $runs->records[2] = ['status' => 'running', 'storage_path' => '/other', 'startedon' => 1];
        $runs->records[3] = ['status' => 'success', 'storage_path' => $this->directory, 'startedon' => 1];

        self::assertSame(1, (new InterruptedRuns($runs))->closeLocked($this->directory, 5));
        self::assertSame(['error', 'running', 'success'], array_column($runs->records, 'status'));
    }
}
