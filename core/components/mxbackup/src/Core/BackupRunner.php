<?php

namespace MxBackup\Core;

use MxBackup\Core\Archive\ArchiveVerifier;
use MxBackup\Core\Archive\ArchiveWriter;
use MxBackup\Core\Config\ConfigValidator;
use MxBackup\Core\Control\BackupCancelledException;
use MxBackup\Core\Control\CancellationToken;
use MxBackup\Core\Contract\PlatformInterface;
use MxBackup\Core\Database\DatabaseDumper;
use MxBackup\Core\Database\SchemaObjects;
use MxBackup\Core\Files\OutputFile;
use MxBackup\Core\Database\TableSelector;
use MxBackup\Core\Delivery\MailDelivery;
use MxBackup\Core\Files\FileCollector;
use MxBackup\Core\Files\FileRuleMatcher;
use MxBackup\Core\Masking\DevMasking;
use MxBackup\Core\Progress\NullProgress;
use MxBackup\Core\Progress\ProgressInterface;
use MxBackup\Core\Report\InterruptedRuns;
use MxBackup\Core\Report\ManifestBuilder;
use MxBackup\Core\Report\PathShortener;
use MxBackup\Core\Report\RunReport;
use MxBackup\Core\Storage\LocalStorage;
use MxBackup\Core\Storage\Remote\RemoteStorageFactory;
use MxBackup\Core\Storage\ArchiveName;
use MxBackup\Core\Storage\RemoteDelivery;
use MxBackup\Core\Storage\RemoteRetentionPolicy;
use MxBackup\Core\Storage\RetentionPolicy;
use MxBackup\Core\Storage\DiskSpace;
use MxBackup\Core\Storage\StoragePathResolver;
use MxBackup\Core\Storage\WebRoot;
use MxBackup\Core\Storage\RunLock;
use RuntimeException;

class BackupRunner
{
    // Единственная строка, которой ядро линии MODX 2 отличается от линии MODX 3:
    // версия попадает в manifest архива, а нумерация у линий разная
    // (мажор означает платформу).
    const VERSION = '1.9.1-rc';

    private $platform;
    private $storage;
    private $lock;
    private $progress;

    public function __construct(PlatformInterface $platform, ?ProgressInterface $progress = null)
    {
        $this->platform = $platform;
        $this->storage = new LocalStorage();
        $this->lock = new RunLock();
        // По умолчанию прогона не видно: индикация нужна человеку у терминала, а
        // в manager и cron она только мусорит в вывод.
        $this->progress = $progress ?: new NullProgress();
    }

    public function run(array $config, $dryRun = false)
    {
        $started = $this->platform->now();
        $report = new RunReport($started);
        $profile = isset($config['profile']) && is_array($config['profile']) ? $config['profile'] : [];
        $profileName = isset($profile['name']) ? (string) $profile['name'] : 'unknown';
        $mode = isset($profile['mode']) ? (string) $profile['mode'] : 'unknown';
        $runId = 0;
        $workspace = null;
        $archivePath = null;
        $temporary = null;
        $cancellation = null;
        $cancellationMarker = null;
        $report->shorten(new PathShortener(
            $this->platform->getSiteRoot(),
            (new StoragePathResolver())->configured($config, rtrim($this->platform->getSiteRoot(), DIRECTORY_SEPARATOR)),
            $this->platform->getCorePath()
        ));

        try {
            $errors = (new ConfigValidator())->validate($config);
            if ($errors) {
                throw new RuntimeException(implode('; ', $errors));
            }

            $siteRoot = realpath($this->platform->getSiteRoot());
            if (!$siteRoot) {
                throw new RuntimeException('Корень сайта не существует.');
            }
            $storagePath = (new StoragePathResolver())->resolve($config, $siteRoot);
            $report->shorten(new PathShortener($siteRoot, $storagePath, $this->platform->getCorePath()));
            $this->lock->acquire($storagePath, isset($config['lock_ttl_minutes']) ? $config['lock_ttl_minutes'] : 720);

            // Под блокировкой живых временных артефактов быть не может, значит
            // всё найденное осталось от запуска, убитого извне (SIGKILL минует
            // finally). Исключение — вложенный запуск: restore зовёт нас ради
            // страховочной копии и передаёт свой рабочий каталог в
            // preserve_paths. Молча не удаляем: в отчёте видно, что подчистили.
            $preserve = isset($config['preserve_paths']) && is_array($config['preserve_paths'])
                ? $config['preserve_paths']
                : [];
            $orphans = $this->storage->purgeOrphans($storagePath, $preserve);
            if ($orphans) {
                $report->notice('Удалены незавершённые артефакты прошлого запуска: ' . implode(', ', $orphans));
                $this->platform->log('warning', 'Удалены незавершённые артефакты прошлого запуска.', [
                    'profile' => $profileName,
                    'artifacts' => $orphans,
                ]);
            }

            (new InterruptedRuns($this->platform->runs()))->closeLocked($storagePath, $this->platform->now());
            if (!empty($config['web_root']) && WebRoot::contains($config['web_root'], $storagePath)) {
                $report->warning('Каталог хранения находится внутри корня веб-сервера: архивы могут быть доступны по прямой ссылке. Задайте каталог вне его.');
            }

            $runId = $this->platform->runs()->start([
                'profile' => $profileName,
                'mode' => $mode,
                'status' => 'running',
                'storage_path' => $storagePath,
                'startedon' => $started,
            ]);
            if (!$runId) {
                throw new RuntimeException('Не удалось создать запись в истории backup.');
            }
            $cancellationMarker = rtrim($storagePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.mxbackup-cancel-' . $runId;
            $cancellation = new CancellationToken($this->platform->runs(), $runId, 0.2, $cancellationMarker);
            // Тик долгих стадий: и точка отмены, и keepalive базы. Упаковка
            // архива с выгрузкой идут минутами без единого запроса, за это время
            // сервер закрывает соединение по своему таймауту, и следующая
            // запись в историю падает с «MySQL server has gone away».
            $database = $this->platform->database();
            $tick = static function () use ($cancellation, $database) {
                $cancellation->checkpoint();
                $database->keepAlive();
            };
            $this->platform->log('info', 'Запуск резервного копирования.', [
                'run_id' => $runId,
                'profile' => $profileName,
                'mode' => $mode,
                'dry_run' => (bool) $dryRun,
            ]);

            $fileExcludes = $profile['files']['exclude'];
            $private = isset($config['private_paths']) ? $config['private_paths'] : [];
            foreach (array_merge([$storagePath], $private) as $path) {
                $path = realpath($path) ?: $path;
                if (strpos($path . DIRECTORY_SEPARATOR, $siteRoot . DIRECTORY_SEPARATOR) === 0) {
                    $relative = ltrim(substr($path, strlen($siteRoot)), DIRECTORY_SEPARATOR);
                    $fileExcludes[] = str_replace(DIRECTORY_SEPARATOR, '/', $relative) . (is_file($path) ? '' : '/');
                }
            }
            $this->progress->plan($this->planStages($profile, $dryRun));

            $matcher = new FileRuleMatcher($profile['files']['include'], $fileExcludes);
            $collector = new FileCollector();
            $files = [];
            $fileBytes = 0;
            // Сколько файлов найдётся, заранее неизвестно: обход дерева и есть
            // работа этой стадии. Поэтому счётчик без общего числа.
            $this->progress->stage('Сбор файлов');
            foreach ($collector->collect($siteRoot, $matcher) as $file) {
                $cancellation->checkpoint();
                $files[] = $file;
                $fileBytes += $file['size'];
                $this->progress->advance(1, isset($file['relative']) ? $file['relative'] : null);
            }
            // Копия неполна, если хоть что-то из запрошенного в неё не попало.
            $incomplete = $collector->getWarnings();
            foreach ($incomplete as $warning) {
                $report->warning($warning);
            }
            $report->set('files', count($files));
            $report->set('file_bytes', $fileBytes);
            $report->set('files_excluded', $collector->getExcludedCount());

            $databaseConfig = $profile['database'];
            $this->progress->stage('Подготовка базы');
            $tables = (new TableSelector())->select(
                $this->platform->database()->listTables(),
                isset($databaseConfig['include_tables']) ? $databaseConfig['include_tables'] : ['*'],
                isset($databaseConfig['exclude_tables']) ? $databaseConfig['exclude_tables'] : []
            );
            $cancellation->checkpoint(true);
            $report->set('tables', count($tables));
            $report->set('table_names', $tables);
            $report->set('dry_run', (bool)$dryRun);

            $masking = $mode === 'dev' ? new DevMasking($profile) : null;
            foreach (['masking_tables', 'truncated_tables'] as $key) {
                $report->set($key, []);
            }
            $report->set('masked_columns', 0);
            if ($masking) {
                $this->progress->total(count($tables));
                $masking->plan($tables, function ($table) use ($cancellation) {
                    $cancellation->checkpoint();
                    $this->progress->advance(1, $table);
                    return $this->platform->database()->describeTable($table);
                }, $report);
            }
            $encryption = isset($profile['encryption']) && is_array($profile['encryption'])
                ? $profile['encryption']
                : ['enabled' => false, 'password' => ''];
            $encrypted = !empty($encryption['enabled']);
            $report->set('encrypted', $encrypted);
            if ($encrypted) {
                $report->set('encryption_method', 'zip-aes-256');
            }

            if ($dryRun) {
                $cancellation->checkpoint(true);
                $report->complete($this->platform->now());
                if (!$this->platform->runs()->finish($runId, [
                    'status' => $report->toArray()['status'],
                    'report_json' => $report->toArray(),
                    'completedon' => $this->platform->now(),
                ])) {
                    throw new RuntimeException('Не удалось завершить запись в истории backup.');
                }
                $this->platform->log('info', 'Dry-run завершён.', [
                    'run_id' => $runId,
                    'profile' => $profileName,
                ]);
                return new BackupResult(true, null, $report->toArray());
            }

            $space = new DiskSpace();
            $space->assertFits($storagePath, $files);
            $workspace = $this->storage->createWorkspace($storagePath);
            $sqlPath = $workspace . DIRECTORY_SEPARATOR . 'database.sql';
            $this->progress->stage('Дамп базы', count($tables));
            $objects = new SchemaObjects(
                $this->platform->database(),
                isset($databaseConfig['include_tables']) ? $databaseConfig['include_tables'] : ['*'],
                isset($databaseConfig['exclude_tables']) ? $databaseConfig['exclude_tables'] : []
            );
            $databaseReport = (new DatabaseDumper($this->platform->database(), $masking ? $masking->getMasker() : null, $objects))->dump(
                $sqlPath,
                $tables,
                isset($config['batch_size']) ? (int)$config['batch_size'] : 500,
                $tick,
                $this->progress
            );
            foreach ($databaseReport['warnings'] as $warning) {
                $report->warning($warning);
                $incomplete[] = $warning;
            }
            foreach ($databaseReport['notices'] as $notice) {
                $report->notice($notice);
            }
            $report->set('database', $databaseReport);

            $maskingStatus = $masking ? $masking->conclude($report) : 'not_applied';

            $manifest = (new ManifestBuilder())->build([
                'masking' => $maskingStatus,
                'mxbackup_version' => self::VERSION,
                'modx_version' => $this->platform->getPlatformVersion(),
                'profile' => $profileName,
                'mode' => $mode,
                'created_at' => $started,
                'payload_checksums' => ['database.sql' => $databaseReport['checksum']],
            ], $report);
            $manifestPath = $workspace . DIRECTORY_SEPARATOR . 'mxbackup-manifest.json';
            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($manifestJson === false) {
                throw new RuntimeException('Манифест архива не сформирован: ' . json_last_error_msg());
            }
            OutputFile::put($manifestPath, $manifestJson);
            $cancellation->checkpoint(true);

            $space->assertFits($storagePath, $files);

            $format = $profile['format'];
            $extension = $format === 'zip' ? 'zip' : 'tar.gz';
            $baseName = ArchiveName::base($profileName, $started);
            $temporary = $storagePath . DIRECTORY_SEPARATOR . '.' . $baseName . '.part.' . $extension;
            $archivePassword = $encrypted ? (string) $encryption['password'] : null;

            // Помимо файлов сайта в архив ложатся database.sql и манифест —
            // отсюда +2 к общему счётчику.
            $this->progress->stage('Упаковка архива', count($files) + 2);
            $packed = (new ArchiveWriter())->write(
                $temporary,
                $format,
                $files,
                $sqlPath,
                $manifestPath,
                $archivePassword,
                $tick,
                $this->progress
            );
            foreach ($packed->getUnreadable() as $name) {
                $message = 'Файл не прочитан и в копию не попал: ' . $name;
                $report->warning($message);
                $incomplete[] = $message;
            }
            foreach ($packed->getChanged() as $name) {
                $report->notice('Файл менялся во время копирования: ' . $name);
            }
            foreach ($packed->getMissing() as $name) {
                $report->notice('Файл удалён во время копирования: ' . $name);
            }
            $report->set('files_changed', $packed->getChanged());
            $report->set('complete', !$incomplete);

            // Готовой копия считается, только если читается целиком: до этого
            // места архив остаётся под временным именем.
            $this->progress->stage('Проверка архива', filesize($temporary) ?: null);
            $report->set('verified', (new ArchiveVerifier())->verify(
                $temporary,
                $format,
                $packed->getEntries(),
                $databaseReport['checksum'],
                $archivePassword,
                $tick,
                $this->progress
            ));
            $suffix = ($incomplete ? ArchiveName::PARTIAL : '') . '.' . $extension;
            $final = $storagePath . DIRECTORY_SEPARATOR . $baseName . $suffix;
            if (is_file($final)) {
                $final = $storagePath . DIRECTORY_SEPARATOR . $baseName . '-' . bin2hex(random_bytes(3)) . $suffix;
            }
            $archivePath = $this->storage->finalize($temporary, $final);
            $archiveSize = filesize($archivePath) ?: 0;
            $this->progress->stage('Контрольная сумма', $archiveSize);
            $archiveChecksum = $this->hashFile($archivePath, $tick);
            $report->set('archive_size', $archiveSize);
            $report->set('archive_checksum', $archiveChecksum);

            $uploaded = $this->uploadToRemote($profile, $archivePath, $archiveChecksum, $report, $runId, $cancellation, $tick, $config, (bool) $incomplete);

            // Локальная глубина при удавшейся выгрузке считается по keep_local:
            // держать на машине семь копий по 150 МБ, когда они же лежат в
            // облаке, — это диск, который рано или поздно кончится.
            //
            // ⚠️ Минимум — одна копия. Последний архив остаётся на диске всегда:
            // он уже создан, места не добавит, а восстановление из него не
            // зависит ни от сети, ни от того, жив ли доступ к бакету.
            $localCount = isset($config['retention']['count']) ? (int) $config['retention']['count'] : 10;
            $remote = isset($profile['remote']) && is_array($profile['remote']) ? $profile['remote'] : [];
            if ($uploaded && array_key_exists('keep_local', $remote)) {
                $localCount = max(1, (int) $remote['keep_local']);
            }

            $deleted = (new RetentionPolicy())->cleanup(
                $storagePath,
                $profileName,
                isset($config['retention']['days']) ? (int)$config['retention']['days'] : 30,
                $localCount,
                $this->platform->now(),
                array_merge([$archivePath], $preserve),
                (bool) $incomplete
            );
            $report->set('retention_deleted', array_map('basename', $deleted));

            // Письмо — последним: оно сообщает итог вместе с доставкой.
            $report->complete($this->platform->now());
            $mailResult = (new MailDelivery($this->platform->mailer()))->deliver(
                isset($config['mail']) ? $config['mail'] : [],
                $archivePath,
                $report->toArray()
            );
            if (!$mailResult->isSent() && !empty($config['mail']['enabled'])) {
                $report->warning($mailResult->getMessage());
            }
            $report->set('mail', $mailResult->toArray());

            $report->complete($this->platform->now());

            if (!$this->platform->runs()->finish($runId, [
                'status' => $report->toArray()['status'],
                'archive_path' => $archivePath,
                'archive_size' => $archiveSize,
                'archive_checksum' => $archiveChecksum,
                'manifest_json' => $manifest,
                'report_json' => $report->toArray(),
                'email_sent' => $mailResult->isSent(),
                'completedon' => $this->platform->now(),
            ])) {
                throw new RuntimeException('Не удалось завершить запись в истории backup.');
            }
            $this->platform->log('info', 'Резервная копия создана.', [
                'run_id' => $runId,
                'profile' => $profileName,
                'status' => $report->toArray()['status'],
                'archive_size' => $archiveSize,
                'encrypted' => $encrypted,
            ]);
            return new BackupResult(true, $archivePath, $report->toArray());
        } catch (BackupCancelledException $e) {
            if ($archivePath && is_file($archivePath)) {
                @unlink($archivePath);
                $archivePath = null;
            }
            $report->cancel($this->platform->now());
            if ($runId) {
                $this->platform->runs()->finish($runId, [
                    'status' => 'cancelled',
                    'archive_path' => null,
                    'report_json' => $report->toArray(),
                    'error' => null,
                    'completedon' => $this->platform->now(),
                ]);
            }
            $this->platform->log('warning', $e->getMessage(), ['run_id' => $runId, 'profile' => $profileName]);
            throw $e;
        } catch (\Throwable $e) {
            $report->error($e->getMessage());
            $report->complete($this->platform->now());
            if ($runId) {
                $this->platform->runs()->finish($runId, [
                    'status' => 'error',
                    'archive_path' => $archivePath,
                    'report_json' => $report->toArray(),
                    'error' => $report->shortened($e->getMessage()),
                    'completedon' => $this->platform->now(),
                ]);
            }
            $this->platform->log('error', $report->shortened($e->getMessage()), [
                'run_id' => $runId,
                'profile' => $profileName,
                'mode' => $mode,
            ]);
            throw $e;
        } finally {
            if ($workspace) {
                $this->storage->removeTree($workspace);
            }
            if ($temporary && is_file($temporary)) {
                @unlink($temporary);
            }
            if ($cancellationMarker && is_file($cancellationMarker)) {
                @unlink($cancellationMarker);
            }
            // Закрывает незавершённую стадию и на ошибке: по последней строке
            // видно, на чём прогон оборвался.
            $this->progress->finish();
            $this->lock->release();
        }
    }

    /**
     * Выгрузить готовый архив в удалённое хранилище и почистить там старьё.
     *
     * ⚠️ Неудача выгрузки — предупреждение, а не ошибка прогона: копия снята и
     * лежит на диске, то есть работа сделана. Падать здесь значило бы объявить
     * успешный бэкап неудавшимся из-за недоступной сети — и, что хуже, приучить
     * смотреть на красный статус как на норму.
     *
     * Из этого же следует, что при неудаче локальная ротация считается по
     * обычному retention, а не по keep_local: удалять с диска то, что не уехало,
     * нельзя (см. вызывающий код — он смотрит на возвращённое значение).
     *
     * @return bool Выгрузка удалась.
     */
    private function uploadToRemote(array $profile, $archivePath, $archiveChecksum, RunReport $report, $runId, CancellationToken $cancellation, callable $tick, array $config, $incomplete)
    {
        $s3Upload = isset($config['s3_upload']) && is_array($config['s3_upload']) ? $config['s3_upload'] : [];
        if ($s3Upload) {
            if (!isset($profile['remote']) || !is_array($profile['remote'])) {
                $profile['remote'] = [];
            }
            $s3 = isset($profile['remote']['s3']) && is_array($profile['remote']['s3']) ? $profile['remote']['s3'] : [];
            foreach (['multipart_threshold_mb', 'part_size_mb', 'part_retries'] as $key) {
                if (array_key_exists($key, $s3Upload)) {
                    $s3[$key] = $s3Upload[$key];
                }
            }
            $profile['remote']['s3'] = $s3;
        }

        try {
            $storage = $this->createRemoteStorage($profile);
        } catch (\Throwable $e) {
            $report->warning('Удалённое хранилище настроено неверно: ' . $e->getMessage());
            $report->set('remote', ['status' => 'misconfigured', 'error' => $e->getMessage()]);

            return false;
        }

        if ($storage === null) {
            return false;
        }

        $startedAt = $this->platform->now();
        $name = basename($archivePath);

        try {
            $cancellation->checkpoint(true);
            $this->progress->stage('Выгрузка в ' . $storage->describe(), filesize($archivePath) ?: null);
            $delivery = (new RemoteDelivery($storage))->deliver($archivePath, [
                'sha256' => (string) $archiveChecksum,
                'profile' => isset($profile['name']) ? (string) $profile['name'] : '',
                'mxbackup' => self::VERSION,
            ], $tick, $this->progress);
            $cancellation->checkpoint(true);
        } catch (\Throwable $e) {
            if ($e instanceof BackupCancelledException) {
                throw $e;
            }
            $report->warning('Архив не выгружен в ' . $storage->describe() . ': ' . $e->getMessage());
            $report->set('remote', [
                'status' => 'error',
                'storage' => $storage->describe(),
                'error' => $e->getMessage(),
            ]);
            $this->platform->log('warning', 'Выгрузка архива в удалённое хранилище не удалась.', [
                'run_id' => $runId,
                'storage' => $storage->describe(),
                'error' => $report->shortened($e->getMessage()),
            ]);

            return false;
        }

        $retention = new RemoteRetentionPolicy();
        $cleanup = $retention->cleanup(
            $storage,
            isset($profile['name']) ? (string) $profile['name'] : '',
            isset($profile['remote']['retention']['days']) ? (int) $profile['remote']['retention']['days'] : 0,
            isset($profile['remote']['retention']['count']) ? (int) $profile['remote']['retention']['count'] : 0,
            $this->platform->now(),
            [$name],
            $incomplete
        );
        foreach ($cleanup['errors'] as $error) {
            $report->warning('Не удалось убрать старый архив из хранилища: ' . $error);
        }

        $report->set('remote', [
            'status' => 'ok',
            'storage' => $storage->describe(),
            'location' => $delivery['location'],
            'confirmed_by' => $delivery['confirmed_by'],
            'seconds' => max(0, $this->platform->now() - $startedAt),
            'deleted' => $cleanup['deleted'],
        ]);
        $this->platform->log('info', 'Архив выгружен в удалённое хранилище.', [
            'run_id' => $runId,
            'location' => $delivery['location'],
            'deleted' => count($cleanup['deleted']),
        ]);

        return true;
    }

    /**
     * Сборка удалённого хранилища по профилю.
     *
     * protected ради тестов: иначе поведение при недоступном хранилище
     * проверялось бы только реальной сетевой ошибкой, то есть медленно и
     * недетерминированно.
     *
     * @return \MxBackup\Core\Contract\RemoteStorageInterface|null
     */
    protected function createRemoteStorage(array $profile)
    {
        return RemoteStorageFactory::create($profile);
    }

    /**
     * Список стадий для индикатора — чтобы человек видел «[3/6]», а не
     * бесконечную ленту непонятной длины.
     *
     * ⚠️ Стадия выгрузки попадает в план по настройке профиля, а не по факту
     * успеха: неудача выгрузки прогон не валит, и план от неё меняться не должен.
     *
     * @return string[]
     */
    private function planStages(array $profile, $dryRun)
    {
        $stages = ['Сбор файлов', 'Подготовка базы'];
        if ($dryRun) {
            return $stages;
        }
        $stages[] = 'Дамп базы';
        $stages[] = 'Упаковка архива';
        $stages[] = 'Проверка архива';
        $stages[] = 'Контрольная сумма';
        $driver = isset($profile['remote']['driver']) ? trim((string) $profile['remote']['driver']) : '';
        if ($driver !== '' && $driver !== 'none') {
            $stages[] = 'Выгрузка в хранилище';
        }

        return $stages;
    }

    private function hashFile($path, callable $tick)
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть архив для подсчёта SHA-256.');
        }
        $context = hash_init('sha256');
        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 1024 * 1024);
                if ($chunk === false) {
                    throw new RuntimeException('Не удалось прочитать архив для подсчёта SHA-256.');
                }
                if ($chunk !== '') {
                    hash_update($context, $chunk);
                    $tick();
                    $this->progress->advance(strlen($chunk));
                }
            }
        } finally {
            fclose($handle);
        }
        return hash_final($context);
    }
}
