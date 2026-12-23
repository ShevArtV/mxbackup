<?php

namespace MxBackup\Tests;

use MxBackup\Core\Config\ConfigFile;
use MxBackup\Core\Config\ConfigLoader;
use MxBackup\Core\Config\LegacyConfigMigration;
use MxBackup\Core\Config\PhpArrayReader;
use MxBackup\Core\Config\PrivateFiles;
use MxBackup\Core\Config\ProfileStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Перенос настроек прежних версий: без исполнения, без потерь, секреты отдельно. */
final class LegacyConfigMigrationTest extends TestCase
{
    private $root;
    private $dir;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mxb-legacy-' . bin2hex(random_bytes(5));
        $this->dir = $this->root . '/profiles';
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function legacy($name, array $profile)
    {
        file_put_contents($this->dir . '/' . $name . '.php', "<?php\n\nreturn " . var_export($profile, true) . ";\n");
    }

    private function profile()
    {
        return [
            'name' => 's3', 'mode' => 'prod', 'active' => true, 'description' => "Копия «ночная» \\ 'сайта'\nвторая строка",
            'format' => 'zip', 'encryption' => ['enabled' => true, 'password' => "Pa'ss\\w\"ord$1"],
            'files' => ['include' => ['*'], 'exclude' => []], 'database' => ['include_tables' => ['*'], 'exclude_tables' => []],
            'masking' => ['standard' => false, 'rules' => [['id' => 3, 'value' => null, 'priority' => -5, 'active' => false]]],
            'remote' => ['driver' => 's3', 'keep_local' => 2, 'retention' => ['days' => 0, 'count' => 7],
                's3' => ['bucket' => 'b', 'access_key' => 'AKDEMO', 'secret_key' => 'SKDEMO', 'session_token' => '']],
            'createdon' => 10, 'editedon' => 20,
        ];
    }

    public function testProfileMovesWithoutLossAndSecretsLeaveIt()
    {
        $this->legacy('s3', $this->profile());
        $migration = new LegacyConfigMigration($this->dir);
        self::assertSame(['s3'], $migration->profiles());
        self::assertSame([], $migration->getErrors());
        self::assertFileDoesNotExist($this->dir . '/s3.php');

        $loaded = (new ProfileStore($this->dir))->find('s3');
        $expected = $this->profile();
        unset($expected['remote']['s3']['session_token']);
        self::assertEquals($expected, $loaded);

        $plain = '';
        foreach (array_merge([$this->dir . '/s3.json'], glob($this->dir . '/.secrets/*')) as $file) {
            $plain .= file_get_contents($file);
        }
        self::assertStringNotContainsString('SKDEMO', $plain);
        self::assertStringNotContainsString('AKDEMO', $plain);
        self::assertStringNotContainsString('ss\\w', $plain);
        self::assertStringStartsWith('<?php exit; ?>', file_get_contents($this->dir . '/.secrets/secrets.php'));
    }

    public function testExecutableConfigIsNeverRun()
    {
        $marker = $this->root . '/executed';
        $code = '<?php return ["a" => file_put_contents(' . var_export($marker, true) . ', "x")];';
        file_put_contents($this->dir . '/bad.php', $code);
        file_put_contents($this->root . '/image.jpg', $code);
        file_put_contents($this->root . '/config.php', $code);

        $migration = new LegacyConfigMigration($this->dir);
        self::assertSame([], $migration->profiles());
        self::assertNull($migration->configFile($this->root . '/config.php'));
        self::assertCount(2, $migration->getErrors());
        self::assertFileExists($this->dir . '/bad.php');
        foreach (['image.jpg', 'config.php'] as $file) {
            try {
                (new ConfigLoader())->load($this->root . '/' . $file);
                self::fail($file);
            } catch (RuntimeException $e) {
                self::assertStringContainsString('JSON', $e->getMessage());
            }
        }
        $store = new ProfileStore($this->dir);
        $store->save(['name' => 'good', 'active' => true]);
        self::assertSame(['good'], array_keys($store->runnable('good')));
        try {
            $store->runnable('bad');
            self::fail('bad');
        } catch (RuntimeException $e) {
            self::assertFileDoesNotExist($marker);
        }
        self::assertFileDoesNotExist($marker);

        // Непереведённый профиль не подменяется умолчаниями.
        $this->expectException(RuntimeException::class);
        (new ProfileStore($this->dir))->all(true);
    }

    public function testSharedConfigMovesAndOldPathStillLeadsToIt()
    {
        $path = $this->root . '/mxbackup.php';
        file_put_contents($path, "<?php\n// настройки\nreturn array('storage_path' => __DIR__ . '/copies', 'retention' => ['days' => 0x10, 'count' => 5,],"
            . " 'profiles' => ['s3' => ['remote' => ['s3' => ['secret_key' => 'from-file']]]]);\n");
        $this->legacy('s3', $this->profile());
        $migration = new LegacyConfigMigration($this->dir);
        $migration->profiles();
        $target = $migration->configFile($path);

        self::assertSame([], $migration->getErrors());
        self::assertSame($this->root . '/mxbackup.json', $target);
        self::assertFileDoesNotExist($path);
        $config = (new ConfigLoader())->load($path);
        self::assertSame($this->root . '/copies', $config['storage_path']);
        self::assertSame(['days' => 16, 'count' => 5], $config['retention']);
        self::assertStringNotContainsString('from-file', file_get_contents($target));

        $private = new PrivateFiles(new ProfileStore($this->dir));
        $config = $private->complete($config, $target);
        self::assertSame('from-file', $config['profiles']['s3']['remote']['s3']['secret_key']);
        self::assertSame('AKDEMO', $config['profiles']['s3']['remote']['s3']['access_key']);
        self::assertSame([$this->dir . '/.secrets'], $private->paths());
    }

    /** Прежний файл, не попавший под перенос, работает как раньше; окружение читается при запуске. */
    public function testLegacyFilesKeepWorkingWithoutMigration()
    {
        $path = $this->root . '/cron.php';
        file_put_contents($path, "<?php return ['profiles' => ['s3' => ['encryption' => ['password' => getenv('MXB_TEST_SECRET')]]]];");
        file_put_contents($this->dir . '/s3.php', "<?php return ['remote' => ['s3' => ['secret_key' => getenv('MXB_TEST_SECRET')]]];");
        $migration = new LegacyConfigMigration($this->dir);
        self::assertSame([], $migration->profiles());
        self::assertNull($migration->configFile($path));
        self::assertSame([], $migration->getErrors());

        putenv('MXB_TEST_SECRET=from-env');
        $store = new ProfileStore($this->dir);
        $profiles = $store->runnable('s3');
        $config = (new ConfigLoader())->load($path);
        $private = new PrivateFiles($store);
        $private->complete($config, $path);
        putenv('MXB_TEST_SECRET');
        self::assertSame('from-env', $profiles['s3']['remote']['s3']['secret_key']);
        self::assertSame('from-env', $config['profiles']['s3']['encryption']['password']);
        self::assertContains($path, $private->paths());
        self::assertContains($this->dir . '/s3.php', $private->paths());

        $store->save($profiles['s3']);
        self::assertFileDoesNotExist($this->dir . '/s3.php');
        self::assertSame('from-env', $store->find('s3')['remote']['s3']['secret_key']);
    }

    public function testConfigWithSecretsInsideIsKeptOutOfArchive()
    {
        $path = $this->root . '/own.json';
        ConfigFile::write($path, ['profiles' => ['x' => ['encryption' => ['password' => 'p']]]]);
        $private = new PrivateFiles(new ProfileStore($this->dir));
        $private->complete((new ConfigLoader())->load($path), $path);
        self::assertContains($path, $private->paths());
    }

    public function testBrokenProfileStaysVisibleInList()
    {
        $store = new ProfileStore($this->dir);
        $store->save(['name' => 'prod', 'mode' => 'prod', 'active' => true]);
        file_put_contents($this->dir . '/own.php', '<?php $x = 1; return ["mode" => $x];');
        $list = $store->listing();
        self::assertSame(['own', 'prod'], array_keys($list));
        self::assertFalse($list['own']['active']);
        self::assertStringContainsString('JSON', $list['own']['description']);
        self::assertTrue($list['prod']['active']);
    }

    public function testPathsAndFallbacksAreUnderstood()
    {
        $file = $this->root . '/shared.php';
        file_put_contents($file, <<<'PHP'
<?php
return [
    'near' => dirname(__DIR__) . '/backups',
    'up' => dirname(__FILE__, 2) . '/x',
    'env' => getenv('MXB_TEST_ABSENT') ?: '/var/backups',
    'null' => null ?? 'second',
    'zero' => 0 ?? 'second',
    'choice' => ('a' ? 'yes' : 'no') . '!',
];
PHP
        );
        $reader = new PhpArrayReader();
        self::assertSame([
            'near' => dirname($this->root) . '/backups', 'up' => dirname($this->root) . '/x', 'env' => '/var/backups',
            'null' => 'second', 'zero' => 0, 'choice' => 'yes!',
        ], $reader->read($file));
        self::assertTrue($reader->usesEnvironment());
    }

    /** @dataProvider unsupported */
    public function testOnlyLiteralsAreUnderstood($source)
    {
        file_put_contents($this->root . '/x.php', $source);
        $this->expectException(RuntimeException::class);
        (new PhpArrayReader())->read($this->root . '/x.php');
    }

    public function unsupported()
    {
        return [
            ['<?php system("id"); return [];'],
            ['<?php return [1]; system("id");'],
            ['<?php return include "/etc/hostname";'],
            ['<?php return ["a" => "{$_GET[\'x\']}"];'],
            ['<?php return [PHP_VERSION];'],
            ['<?php return "text";'],
            ['<?php return [1'],
            ['GIF89a'],
        ];
    }
}
