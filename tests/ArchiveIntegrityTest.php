<?php

namespace MxBackup\Tests;

use MxBackup\Core\Archive\ArchiveVerifier;
use MxBackup\Core\Archive\ArchiveWriter;
use MxBackup\Core\Restore\ArchiveReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Архив читается целиком, что бы ни происходило с файлами во время упаковки, а
 * повреждённый готовым не считается.
 */
final class ArchiveIntegrityTest extends TestCase
{
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mxb-integrity-' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/out', 0700, true);
        file_put_contents($this->dir . '/database.sql', "SET NAMES utf8mb4;\n");
        file_put_contents($this->dir . '/manifest.json', json_encode([
            'schema' => 1, 'mxbackup_version' => '1.9.1-rc', 'status' => 'payload_ready', 'modx_version' => '2.8.8-pl', 'profile' => 'prod', 'mode' => 'prod',
            'payload_checksums' => ['database.sql' => hash_file('sha256', $this->dir . '/database.sql')],
        ]));
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rwX ' . escapeshellarg($this->dir) . '; rm -rf ' . escapeshellarg($this->dir));
    }

    public function formats()
    {
        return [['tar.gz'], ['zip']];
    }

    private function file($name, $content, $declared = null)
    {
        file_put_contents($this->dir . '/' . $name, $content);

        return [
            'absolute' => $this->dir . '/' . $name,
            'relative' => $name,
            'size' => $declared === null ? strlen($content) : $declared,
        ];
    }

    private function pack($format, array $files, ?callable $tick = null)
    {
        $archive = $this->dir . '/a.' . $format;
        $report = (new ArchiveWriter())->write(
            $archive, $format, $files, $this->dir . '/database.sql', $this->dir . '/manifest.json', null, $tick
        );

        return [$archive, $report];
    }

    private function verify($archive, $format, $report)
    {
        return (new ArchiveVerifier())->verify(
            $archive, $format, $report->getEntries(), hash_file('sha256', $this->dir . '/database.sql')
        );
    }

    /** @dataProvider formats */
    public function testFileGrowingWhilePackedLeavesArchiveReadable($format)
    {
        $big = $this->file('big.log', str_repeat("line\n", 2000000));
        $last = $this->file('last.txt', 'last');
        [$archive, $report] = $this->pack($format, [$big, $last], function () {
            file_put_contents($this->dir . '/big.log', str_repeat('grown ', 1000), FILE_APPEND);
            clearstatcache();
        });

        $this->verify($archive, $format, $report);
        (new ArchiveReader())->extract($archive, $this->dir . '/out', null);
        self::assertSame('last', file_get_contents($this->dir . '/out/site/last.txt'));
        self::assertGreaterThanOrEqual(10000000, filesize($this->dir . '/out/site/big.log'));
    }

    public function testChangedAndVanishedFilesAreNamed()
    {
        $shrunk = $this->file('shrunk.log', str_repeat('x', 9000000));
        $calls = 0;
        $gone = $this->file('gone.txt', 'gone');
        unlink($this->dir . '/gone.txt');
        [$archive, $report] = $this->pack('tar.gz', [$shrunk, $gone], function () use (&$calls) {
            if (++$calls < 4) return;
            file_put_contents($this->dir . '/shrunk.log', 'x');
            clearstatcache();
        });

        $this->verify($archive, 'tar.gz', $report);
        self::assertSame(['shrunk.log'], $report->getChanged());
        self::assertSame(['gone.txt'], $report->getMissing());
    }

    /** @dataProvider formats */
    public function testLongNamesSurviveTheRoundTrip($format)
    {
        $name = str_repeat('длинное-', 15) . '.txt';
        [$archive, $report] = $this->pack($format, [$this->file($name, 'long')]);

        $this->verify($archive, $format, $report);
        (new ArchiveReader())->extract($archive, $this->dir . '/out', null);
        self::assertSame('long', file_get_contents($this->dir . '/out/site/' . $name));
    }

    /** @dataProvider formats */
    public function testDamagedArchiveIsRejected($format)
    {
        [$archive, $report] = $this->pack($format, [$this->file('a.bin', random_bytes(300000))]);
        $data = file_get_contents($archive);
        foreach ([substr($data, 0, 200000), substr_replace($data, str_repeat("\0", 64), 150000, 64)] as $damaged) {
            file_put_contents($archive, $damaged);
            try {
                $this->verify($archive, $format, $report);
                self::fail('Повреждённый архив принят.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Проверка архива не пройдена', $e->getMessage());
            }
        }
    }

    public function testArchiveMissingAnEntryIsRejected()
    {
        [$archive, $report] = $this->pack('tar.gz', [$this->file('a.txt', 'a')]);
        $report->added('site/lost.txt', 5);
        $this->expectException(RuntimeException::class);
        $this->verify($archive, 'tar.gz', $report);
    }

    /** Пустой, обычный и крупный файл в зашифрованном ZIP: проверка и распаковка. */
    public function testEncryptedZipIsVerifiedAndExtracted()
    {
        if (!defined('ZipArchive::EM_AES_256')) {
            self::markTestSkipped('libzip без AES');
        }
        $big = random_bytes(5 * 1024 * 1024);
        $files = [$this->file('empty', ''), $this->file('small', 'text'), $this->file('big', $big)];
        $archive = $this->dir . '/a.zip';
        $report = (new ArchiveWriter())->write(
            $archive, 'zip', $files, $this->dir . '/database.sql', $this->dir . '/manifest.json', 'secret-Pass-1'
        );
        $checksum = hash_file('sha256', $this->dir . '/database.sql');
        (new ArchiveVerifier())->verify($archive, 'zip', $report->getEntries(), $checksum, 'secret-Pass-1');

        (new ArchiveReader())->extract($archive, $this->dir . '/out', 'secret-Pass-1');
        self::assertSame('', file_get_contents($this->dir . '/out/site/empty'));
        self::assertSame('text', file_get_contents($this->dir . '/out/site/small'));
        self::assertTrue($big === file_get_contents($this->dir . '/out/site/big'));

        $this->expectException(RuntimeException::class);
        (new ArchiveVerifier())->verify($archive, 'zip', $report->getEntries(), $checksum, 'wrong');
    }
}
