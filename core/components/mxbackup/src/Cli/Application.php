<?php

namespace MxBackup\Cli;

use MxBackup\Bootstrap;
use MxBackup\Core\BackupRunner;
use MxBackup\Core\BackupEstimator;
use MxBackup\Core\Config\ConfigValidator;
use MxBackup\Core\Progress\NullProgress;
use MxBackup\Core\Storage\StoragePathResolver;
use MxBackup\Core\Storage\Remote\RemoteStorageFactory;
use MxBackup\Core\Storage\RetentionPolicy;
use Throwable;

final class Application
{
    private $modx;

    /** Коды возврата: по ним внешний мониторинг судит о прогоне. */
    const EXIT_OK = 0;
    const EXIT_ERROR = 1;
    const EXIT_USAGE = 2;
    const EXIT_WARNING = 3;

    const OPTIONS = [
        'profile', 'storage-path', 'config', 'format', 'mail-to', 'no-mail', 'dry-run', 'no-progress', 'verbose',
        'archive', 'from-remote', 'write', 'scope', 'checksum', 'confirm', 'password-file', 'id', 'modx-root', 'help',
    ];

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    public function run(array $argv)
    {
        $command = isset($argv[1]) ? (string)$argv[1] : 'help';
        $options = $this->parse(array_slice($argv, 2));
        if (!empty($options['verbose'])) {
            $this->modx->setLogTarget('ECHO');
            $this->modx->setLogLevel(\modX::LOG_LEVEL_INFO);
        }

        try {
            if (in_array($command, ['help', '-h', '--help'], true) || !empty($options['help']) || in_array('-h', $argv, true)) {
                $this->help();
                return 0;
            }
            foreach (array_diff(array_keys($options), self::OPTIONS) as $unknown) {
                fwrite(STDERR, 'Неизвестный параметр не учтён: --' . $unknown . PHP_EOL);
            }

            $config = Bootstrap::config($this->modx, $this->toConfig($options));
            if ($command === 'list-profiles') {
                foreach ($config['profiles'] as $name => $profile) {
                    echo $name . "\t" . (isset($profile['mode']) ? $profile['mode'] : 'custom') . PHP_EOL;
                }
                return 0;
            }
            if ($command === 'validate-config') {
                return $this->validate($config);
            }
            if ($command === 'cleanup') {
                return $this->cleanup($config);
            }
            if ($command === 'estimate') {
                echo json_encode(
                    (new BackupEstimator(Bootstrap::platform($this->modx)))->estimate($config),
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ) . PHP_EOL;
                return 0;
            }
            if ($command === 'cancel') {
                $id = isset($options['id']) ? (int) $options['id'] : 0;
                if (!Bootstrap::platform($this->modx)->runs()->requestCancel($id)) {
                    fwrite(STDERR, 'Активный backup не найден.' . PHP_EOL);
                    return 1;
                }
                echo 'Запрошена остановка резервного копирования.' . PHP_EOL;
                return 0;
            }
            if ($command === 'remote-list') {
                return $this->remoteList($config);
            }
            if ($command === 'remote-check') {
                return $this->remoteCheck($config, $options);
            }
            if ($command === 'restore-check' || $command === 'restore') {
                return $this->restore($command, $config, $options);
            }
            if ($command === 'backup' || $command === 'dry-run') {
                $dry = $command === 'dry-run' || !empty($options['dry-run']);
                $result = Bootstrap::runner($this->modx, $this->progress($options))->run($config, $dry);
                echo json_encode([
                    'success' => $result->isSuccess(),
                    'archive' => $result->getArchivePath(),
                    'report' => $result->getReport(),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
                return $this->exitCode($result->getReport());
            }
            fwrite(STDERR, 'Неизвестная команда: ' . $command . PHP_EOL);
            $this->help();
            return 2;
        } catch (Throwable $e) {
            fwrite(STDERR, '[mxBackup] ' . $e->getMessage() . PHP_EOL);
            return 1;
        }
    }

    /**
     * Ноль — копия цела, полна и доставлена всюду, куда настроена доставка.
     * Прочие предупреждения видны в отчёте, но цепочку заданий не обрывают.
     */
    private function exitCode(array $report)
    {
        if ($report['status'] === 'success' || ($report['status'] === 'warning' && !$report['shortfall'])) {
            return self::EXIT_OK;
        }

        return $report['status'] === 'warning' ? self::EXIT_WARNING : self::EXIT_ERROR;
    }

    private function validate(array $config)
    {
        $errors = (new ConfigValidator())->validate($config);
        $profile = $config['profile'];
        $format = $profile['format'];
        if ($format === 'zip' && !class_exists('ZipArchive')) $errors[] = 'Отсутствует ext-zip.';
        if ($format === 'tar.gz' && !function_exists('gzopen')) $errors[] = 'Отсутствует zlib.';
        try {
            $platform = Bootstrap::platform($this->modx);
            $root = realpath($platform->getSiteRoot());
            (new StoragePathResolver())->resolve($config, $root, false);
        } catch (Throwable $e) {
            $errors[] = 'Каталог хранения: ' . $e->getMessage();
        }
        try {
            $tables = Bootstrap::platform($this->modx)->database()->listTables();
            if (!$tables) $errors[] = 'В базе данных не найдено таблиц.';
        } catch (Throwable $e) {
            $errors[] = 'База данных недоступна: ' . $e->getMessage();
        }
        if ($errors) {
            foreach ($errors as $error) fwrite(STDERR, 'ERROR: ' . $error . PHP_EOL);
            return 1;
        }
        echo "Конфигурация корректна.\n";
        return 0;
    }

    private function cleanup(array $config)
    {
        $root = realpath(Bootstrap::platform($this->modx)->getSiteRoot());
        $path = (new StoragePathResolver())->resolve($config, $root);
        $deleted = (new RetentionPolicy())->cleanup(
            $path,
            $config['profile']['name'],
            $config['retention']['days'],
            $config['retention']['count']
        );
        echo json_encode(['profile' => $config['profile']['name'], 'deleted' => array_map('basename', $deleted)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        return 0;
    }

    /**
     * Что лежит в удалённом хранилище профиля.
     */
    private function remoteList(array $config)
    {
        $storage = RemoteStorageFactory::create($config['profile']);
        if ($storage === null) {
            fwrite(STDERR, 'Для профиля ' . $config['profile']['name'] . ' удалённое хранилище не настроено.' . PHP_EOL);
            return 1;
        }

        echo json_encode([
            'storage' => $storage->describe(),
            'archives' => $storage->listArchives(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

        return 0;
    }

    /**
     * Доступ к хранилищу — до того, как в него понадобится что-то положить.
     *
     * Чтение проверяется всегда, запись — по флагу `--write`: пробный объект
     * придётся удалять, а права на удаление есть не у всех (и правильно, что не
     * у всех). Молча оставлять мусор в чужом бакете нельзя.
     */
    private function remoteCheck(array $config, array $options)
    {
        $storage = RemoteStorageFactory::create($config['profile']);
        if ($storage === null) {
            fwrite(STDERR, 'Для профиля ' . $config['profile']['name'] . ' удалённое хранилище не настроено.' . PHP_EOL);
            return 1;
        }

        echo 'Хранилище: ' . $storage->describe() . PHP_EOL;

        $archives = $storage->listArchives();
        echo 'Чтение: доступно, архивов ' . count($archives) . PHP_EOL;

        if (empty($options['write'])) {
            echo 'Запись не проверялась (добавьте --write).' . PHP_EOL;
            return 0;
        }

        $probe = tempnam(sys_get_temp_dir(), 'mxbackup-check');
        file_put_contents($probe, 'mxbackup access check ' . gmdate('c'));
        // Имя нарочно не похоже на архив: listArchives его не увидит, и если
        // удаление не пройдёт, ротация потом не примет его за старую копию.
        $name = '.mxbackup-access-check';

        try {
            $storage->upload($probe, $name, ['purpose' => 'access-check']);
            echo 'Запись: доступна' . PHP_EOL;
        } catch (Throwable $e) {
            @unlink($probe);
            fwrite(STDERR, 'Запись: НЕТ — ' . $e->getMessage() . PHP_EOL);
            return 1;
        }
        @unlink($probe);

        try {
            $storage->delete($name);
            echo 'Удаление: доступно (ротация в хранилище будет работать)' . PHP_EOL;
        } catch (Throwable $e) {
            fwrite(STDERR, 'Удаление: НЕТ — ' . $e->getMessage() . PHP_EOL);
            fwrite(STDERR, 'Пробный объект ' . $name . ' остался в хранилище, уберите его вручную.' . PHP_EOL);
            fwrite(STDERR, 'Ротацию в этом случае должно делать само хранилище (lifecycle-правило).' . PHP_EOL);
            return 1;
        }

        return 0;
    }

    private function restore($command, array $config, array $options)
    {
        // Копия, которую нельзя достать штатной командой, — файл в облаке, а не
        // резервная копия. Архив скачивается во временный каталог и дальше идёт
        // обычным путём: preflight, подтверждение, восстановление.
        if (!empty($options['from-remote'])) {
            $options['archive'] = $this->pullFromRemote($config, (string) $options['from-remote']);
        }

        if (empty($options['archive'])) {
            throw new \RuntimeException('Укажите --archive=/absolute/path/backup.zip или --from-remote=<имя архива>.');
        }
        $password = $this->archivePassword($options);
        // Preflight укладывается в секунды, индикация нужна только самому
        // восстановлению — но раннер один, поэтому прогресс отдаём сразу.
        $runner = Bootstrap::restoreRunner($this->modx, $this->progress($options));
        try {
            $preflight = $runner->preflight(
                $options['archive'],
                $password,
                isset($options['checksum']) ? $options['checksum'] : null
            );
        } catch (\RuntimeException $e) {
            if ($password === null && strpos($e->getMessage(), 'проверьте пароль') !== false && $this->isInteractive()) {
                $password = $this->promptPassword();
                $preflight = $runner->preflight(
                    $options['archive'],
                    $password,
                    isset($options['checksum']) ? $options['checksum'] : null
                );
            } else {
                throw $e;
            }
        }
        if ($command === 'restore-check') {
            echo json_encode($preflight, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            return 0;
        }
        if (empty($options['confirm'])) {
            fwrite(STDERR, 'Preflight пройден. Для восстановления повторите команду с --confirm=' . $preflight['confirmation'] . PHP_EOL);
            return 2;
        }
        $result = $runner->restore(
            $config,
            $options['archive'],
            isset($options['scope']) ? $options['scope'] : 'all',
            $options['confirm'],
            $password,
            isset($options['checksum']) ? $options['checksum'] : null
        );
        echo json_encode([
            'success' => $result->isSuccess(),
            'report' => $result->getReport(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        return $this->exitCode($result->getReport());
    }

    /**
     * Скачать архив из удалённого хранилища в каталог хранения.
     *
     * Кладётся именно туда, а не во временный каталог: восстановление читает
     * архив несколько раз (preflight, затем сама распаковка), а /tmp на
     * хостингах чистится по расписанию и нередко мал для 150 МБ.
     *
     * @return string Путь к скачанному файлу.
     */
    private function pullFromRemote(array $config, $name)
    {
        $storage = RemoteStorageFactory::create($config['profile']);
        if ($storage === null) {
            throw new \RuntimeException('Для профиля ' . $config['profile']['name'] . ' удалённое хранилище не настроено.');
        }

        $root = realpath(Bootstrap::platform($this->modx)->getSiteRoot());
        $path = (new StoragePathResolver())->resolve($config, $root);
        $target = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($name);
        if (is_file($target)) {
            throw new \RuntimeException(
                'Файл уже есть локально: ' . $target . '. Используйте --archive=' . $target
                . ' либо уберите его, если копия повреждена.'
            );
        }

        fwrite(STDERR, 'Скачиваю ' . $name . ' из ' . $storage->describe() . '…' . PHP_EOL);
        $storage->download($name, $target);
        fwrite(STDERR, 'Готово: ' . $target . PHP_EOL);

        return $target;
    }

    private function archivePassword(array $options)
    {
        $environment = getenv('MXBACKUP_ARCHIVE_PASSWORD');
        if ($environment !== false && $environment !== '') return (string)$environment;
        if (empty($options['password-file'])) return null;
        $path = realpath((string)$options['password-file']);
        if ($path === false || !is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Файл пароля не существует или недоступен.');
        }
        $password = rtrim((string)file_get_contents($path), "\r\n");
        if ($password === '') throw new \RuntimeException('Файл пароля пуст.');
        return $password;
    }

    /**
     * Индикатор хода работы.
     *
     * Включён по умолчанию: прогон на большом сайте идёт минутами, и без него
     * непонятно, работает процесс или завис. Вывод идёт в STDERR, поэтому JSON в
     * STDOUT остаётся машиночитаемым, а вне терминала печатаются только начало и
     * итог каждой стадии — в письме cron это как раз то, что нужно, чтобы
     * увидеть, на чём всё оборвалось.
     *
     * @return \MxBackup\Core\Progress\ProgressInterface
     */
    private function progress(array $options)
    {
        if (!empty($options['no-progress'])) {
            return new NullProgress();
        }

        return new ConsoleProgress();
    }

    private function isInteractive()
    {
        return function_exists('stream_isatty') ? @stream_isatty(STDIN) : (function_exists('posix_isatty') && @posix_isatty(STDIN));
    }

    private function promptPassword()
    {
        fwrite(STDERR, 'Пароль архива: ');
        $stty = function_exists('shell_exec') ? @shell_exec('stty -g 2>/dev/null') : null;
        if ($stty) @shell_exec('stty -echo 2>/dev/null');
        $password = fgets(STDIN);
        if ($stty) {
            @shell_exec('stty ' . escapeshellarg(trim($stty)) . ' 2>/dev/null');
            fwrite(STDERR, PHP_EOL);
        }
        $password = rtrim((string)$password, "\r\n");
        if ($password === '') throw new \RuntimeException('Пароль не введён.');
        return $password;
    }

    private function parse(array $arguments)
    {
        $result = [];
        foreach ($arguments as $argument) {
            if (substr($argument, 0, 2) !== '--') continue;
            $parts = explode('=', substr($argument, 2), 2);
            $result[$parts[0]] = count($parts) === 2 ? $parts[1] : true;
        }
        return $result;
    }

    private function toConfig(array $options)
    {
        $config = [];
        foreach (['profile', 'format'] as $key) {
            if (isset($options[$key])) $config[$key] = $options[$key];
        }
        if (isset($options['storage-path'])) $config['storage_path'] = $options['storage-path'];
        if (isset($options['config'])) $config['config_path'] = $options['config'];
        if (isset($options['mail-to'])) {
            $config['mail'] = ['enabled' => true, 'to' => $options['mail-to']];
        }
        if (!empty($options['no-mail'])) {
            $config['mail'] = ['enabled' => false];
        }
        return $config;
    }

    private function help()
    {
        echo 'mxBackup ' . BackupRunner::VERSION . PHP_EOL;
        echo <<<'TXT'

Usage:
  mxbackup.php backup --profile=prod [options]
  mxbackup.php dry-run --profile=dev [options]
  mxbackup.php estimate --profile=prod [options]
  mxbackup.php cancel [--id=RUN_ID]
  mxbackup.php validate-config [options]
  mxbackup.php list-profiles [options]
  mxbackup.php cleanup [options]
  mxbackup.php restore-check --archive=/absolute/path/backup.zip [options]
  mxbackup.php restore --archive=/absolute/path/backup.zip --scope=all --confirm=TOKEN [options]
  mxbackup.php remote-list [options]
  mxbackup.php remote-check [--write] [options]

Options:
  --profile=NAME
  --storage-path=/absolute/path
  --config=/absolute/path/mxbackup.json
  --format=tar.gz|zip
  --mail-to=user@example.test
  --no-mail
  --dry-run
  --no-progress
  --verbose
  --archive=/absolute/path/backup.zip
  --from-remote=mxbackup-prod-20260808-020000.zip
  --write
  --scope=all|files|database
  --checksum=EXPECTED_SHA256
  --confirm=TOKEN
  --password-file=/absolute/path/password.txt

Exit codes:
  0  the archive is verified, complete and delivered (see "warnings" in the report)
  1  error: no backup was made or the restore failed
  2  wrong usage or confirmation is required
  3  the archive is readable but incomplete, not uploaded or not mailed

Password may also be provided via MXBACKUP_ARCHIVE_PASSWORD. It is never printed.

TXT;
    }
}
