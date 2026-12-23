<?php

namespace MxBackup\Core;

use MxBackup\Core\Config\ConfigValidator;
use MxBackup\Core\Config\ConfigResolver;
use MxBackup\Core\Config\Defaults;
use MxBackup\Core\Contract\PlatformInterface;
use MxBackup\Core\Progress\NullProgress;
use MxBackup\Core\Progress\ProgressInterface;
use MxBackup\Core\Report\InterruptedRuns;
use MxBackup\Core\Report\PathShortener;
use MxBackup\Core\Report\RunReport;
use MxBackup\Core\Restore\ArchiveReader;
use MxBackup\Core\Database\SchemaObjects;
use MxBackup\Core\Restore\DatabaseImporter;
use MxBackup\Core\Restore\FileRestorer;
use MxBackup\Core\Storage\ArchiveName;
use MxBackup\Core\Storage\LocalStorage;
use MxBackup\Core\Storage\RetentionPolicy;
use MxBackup\Core\Storage\StoragePathResolver;
use MxBackup\Core\Storage\RunLock;
use RuntimeException;

final class RestoreRunner
{
    private $platform;
    private $reader;
    private $storage;
    private $lock;
    private $safetyBackup;
    private $progress;

    public function __construct(PlatformInterface $platform, ?callable $safetyBackup = null, ?ProgressInterface $progress = null)
    {
        $this->platform = $platform;
        $this->reader = new ArchiveReader();
        $this->storage = new LocalStorage();
        $this->lock = new RunLock();
        $this->safetyBackup = $safetyBackup;
        $this->progress = $progress ?: new NullProgress();
    }

    public function preflight($archivePath, $password = null, $expectedChecksum = null)
    {
        $info = $this->reader->inspect($archivePath, $password);
        if ($expectedChecksum !== null && $expectedChecksum !== ''
            && !hash_equals(strtolower((string)$expectedChecksum), strtolower($info['archive_checksum']))) {
            throw new RuntimeException('Checksum архива не совпадает с историей запуска.');
        }
        $sourceMajor = $this->majorVersion(isset($info['manifest']['modx_version']) ? $info['manifest']['modx_version'] : '');
        $targetMajor = $this->majorVersion($this->platform->getPlatformVersion());
        if ($sourceMajor && $targetMajor && $sourceMajor !== $targetMajor) {
            throw new RuntimeException('Нельзя восстановить архив MODX ' . $sourceMajor . ' в MODX ' . $targetMajor . '.');
        }
        $info['warnings'] = [];
        $sourceVersion = isset($info['manifest']['modx_version']) ? (string)$info['manifest']['modx_version'] : 'unknown';
        if ($sourceVersion !== 'unknown' && $sourceVersion !== $this->platform->getPlatformVersion()) {
            $info['warnings'][] = 'Версия MODX в архиве (' . $sourceVersion . ') отличается от текущей ('
                . $this->platform->getPlatformVersion() . ').';
        }
        if (isset($info['manifest']['mode']) && $info['manifest']['mode'] === 'dev') {
            $info['warnings'][] = 'Архив содержит обезличенную development-базу данных.';
        }
        unset($info['archive_path']);
        return $info;
    }

    public function restore(array $config, $archivePath, $scope, $confirmation, $password = null, $expectedChecksum = null)
    {
        if (!in_array($scope, ['all', 'files', 'database'], true)) {
            throw new RuntimeException('Режим восстановления должен быть all, files или database.');
        }
        $safetyConfig = $this->buildSafetyConfig($config);
        $errors = (new ConfigValidator())->validate($safetyConfig);
        if ($errors) {
            throw new RuntimeException(implode('; ', $errors));
        }
        $started = $this->platform->now();
        $report = new RunReport($started);
        $workspace = null;
        $safetyArchive = null;
        $applied = false;
        $siteRoot = realpath($this->platform->getSiteRoot());
        if ($siteRoot === false) {
            throw new RuntimeException('Корень сайта не существует.');
        }

        try {
            $this->progress->plan($this->planStages($scope));
            $storagePath = (new StoragePathResolver())->resolve($safetyConfig, $siteRoot);
            $report->shorten(new PathShortener($siteRoot, $storagePath, $this->platform->getCorePath()));
            $workspace = $this->storage->createWorkspace($storagePath);
            $this->progress->stage('Распаковка архива');
            $info = $this->reader->extract($archivePath, $workspace, $password, $this->progress);
            if ($expectedChecksum !== null && $expectedChecksum !== ''
                && !hash_equals(strtolower((string)$expectedChecksum), strtolower($info['archive_checksum']))) {
                throw new RuntimeException('Checksum архива не совпадает с историей запуска.');
            }
            if (!hash_equals($info['confirmation'], strtolower(trim((string)$confirmation)))) {
                throw new RuntimeException('Неверный код подтверждения восстановления.');
            }
            $this->assertCompatible($info);

            // Страховочная копия — это вложенный BackupRunner в том же каталоге
            // хранения. Он чистит осиротевшие временные артефакты, поэтому наш
            // рабочий каталог с уже распакованным архивом передаётся как
            // защищённый — иначе restore потеряет данные, которые восстанавливает.
            // Исходный архив защищён от ротации тем же списком.
            $safetyConfig['preserve_paths'] = [$workspace, $archivePath];
            // Распаковка большого архива занимает минуты, за которые сервер
            // базы успевает закрыть простаивающее соединение. Дальше идёт
            // страховочный backup, а он начинается с записи в историю —
            // 11.08.2026 восстановление на этом и падало.
            $this->platform->database()->keepAlive();
            $this->progress->stage('Страховочная копия');
            $safetyArchive = $this->createSafetyBackup($safetyConfig);
            if (ArchiveName::isPartial(basename($safetyArchive))) {
                $report->warning('Страховочная копия неполная: часть файлов или объектов базы в неё не попала.');
            }
            $report->set('operation', 'restore');
            $report->set('scope', $scope);
            $report->set('source_archive', $info['archive_name']);
            $report->set('source_checksum', $info['archive_checksum']);
            $report->set('source_manifest', $info['manifest']);
            $report->set('safety_backup', basename($safetyArchive));
            $report->set('encrypted_source', (bool)$info['encrypted']);
            foreach ($this->preflight($archivePath, $password, $expectedChecksum)['warnings'] as $warning) {
                $report->warning($warning);
            }

            $this->lock->acquire($storagePath, isset($safetyConfig['lock_ttl_minutes']) ? $safetyConfig['lock_ttl_minutes'] : 720);

            // Артефакты, пережившие убитый извне запуск (SIGKILL минует finally):
            // среди них незамаскированный database.sql, поэтому чистим и здесь.
            // $workspace создан до блокировки — исключаем его из уборки.
            $orphans = $this->storage->purgeOrphans($storagePath, [$workspace]);
            if ($orphans) {
                $report->notice('Удалены незавершённые артефакты прошлого запуска: ' . implode(', ', $orphans));
            }

            $this->platform->log('warning', 'Запуск восстановления из резервной копии.', [
                'scope' => $scope,
                'archive' => $info['archive_name'],
                'archive_checksum' => $info['archive_checksum'],
                'safety_backup' => basename($safetyArchive),
            ]);

            $importer = new DatabaseImporter($this->platform->database());
            if ($scope === 'all' || $scope === 'database') {
                // Негодный дамп должен обнаружиться до замены первого файла.
                $importer->check($info['database_path']);
            }
            $applied = true;
            if ($scope === 'all' || $scope === 'files') {
                $this->progress->stage('Восстановление файлов');
                $report->set('restored_files', (new FileRestorer())->restore($info['site_path'], $siteRoot, $this->progress));
            }
            if ($scope === 'all' || $scope === 'database') {
                // Раскладка файлов сайта — снова долгий простой перед потоком SQL.
                $this->platform->database()->keepAlive();
                $this->progress->stage('Импорт базы');
                $objects = new SchemaObjects($this->platform->database());
                $triggers = $objects->triggerNames();
                $imported = $importer->import(
                    $info['database_path'],
                    $this->progress,
                    isset($info['manifest']['mode']) && $info['manifest']['mode'] === 'dev'
                );
                // Триггер исчезает вместе с заменённой таблицей, а копии прежних
                // версий триггеров не содержат.
                $lost = array_diff($triggers, $objects->triggerNames());
                if ($lost) {
                    $report->warning('В архиве нет триггеров, которые были в базе; они остались только в страховочной копии: '
                        . implode(', ', $lost));
                }
                foreach ($imported['warnings'] as $warning) {
                    $report->warning($warning);
                }
                $report->set('restored_database', $imported);
            }
            $this->rotateSafetyBackups($config, $storagePath, [$safetyArchive, $archivePath]);
            $report->complete($this->platform->now());
            // В восстановленной базе остаётся незакрытой запись самой копии.
            (new InterruptedRuns($this->platform->runs()))->closeLocked($storagePath, $this->platform->now());
            $this->saveHistory($info, $report->toArray(), $started);
            $this->platform->log('warning', 'Восстановление завершено.', [
                'scope' => $scope,
                'archive' => $info['archive_name'],
                'safety_backup' => basename($safetyArchive),
            ]);
            return new RestoreResult(true, $report->toArray());
        } catch (\Throwable $e) {
            if ($applied) {
                $e = new RuntimeException($e->getMessage() . ' ' . $this->rollback(
                    $safetyArchive,
                    $this->safetyPassword($safetyConfig),
                    $scope,
                    $siteRoot,
                    $workspace
                ), 0, $e);
            }
            $report->error($e->getMessage());
            $report->complete($this->platform->now());
            $this->platform->log('error', 'Ошибка восстановления: ' . $report->shortened($e->getMessage()), [
                'scope' => $scope,
                'archive' => basename((string)$archivePath),
                'safety_backup' => basename((string) $safetyArchive),
            ]);
            throw $e;
        } finally {
            $this->progress->finish();
            $this->lock->release();
            if ($workspace) $this->storage->removeTree($workspace);
        }
    }

    /**
     * Стадии восстановления. Файлы и база — по scope: показывать «[4/5] Импорт
     * базы» там, где базу не трогают, значит врать про объём работы.
     *
     * @return string[]
     */
    private function planStages($scope)
    {
        $stages = ['Распаковка архива', 'Страховочная копия'];
        if ($scope === 'all' || $scope === 'files') {
            $stages[] = 'Восстановление файлов';
        }
        if ($scope === 'all' || $scope === 'database') {
            $stages[] = 'Импорт базы';
        }

        return $stages;
    }

    private function createSafetyBackup(array $config)
    {
        $safetyConfig = $config;
        $safetyConfig['mail'] = ['enabled' => false, 'to' => '', 'max_attachment_mb' => 0];
        $safetyConfig['retention'] = ['days' => 0, 'count' => 0];
        // Нужна здесь и сейчас, на этой машине: выгрузка только отложила бы
        // восстановление и могла бы его сорвать.
        $safetyConfig['profile']['remote'] = ['driver' => 'none'];
        if ($this->safetyBackup) {
            $path = call_user_func($this->safetyBackup, $safetyConfig);
        } else {
            // Вложенный прогон печатает свои стадии с отступом и собственной
            // нумерацией — иначе шесть стадий backup смешались бы с пятью
            // стадиями restore.
            $result = (new BackupRunner($this->platform, $this->progress->nested()))->run($safetyConfig, false);
            $path = $result->getArchivePath();
        }
        if (!$path || !is_file($path)) {
            throw new RuntimeException('Не удалось создать страховочный backup; восстановление отменено.');
        }
        return $path;
    }

    private function buildSafetyConfig(array $config)
    {
        $safetyConfig = $config;
        $defaults = Defaults::values();
        $prod = isset($config['profiles']['prod']) && is_array($config['profiles']['prod'])
            ? $config['profiles']['prod']
            : [];
        $profile = (new ConfigResolver())->merge($defaults['profiles']['prod'], $prod);
        $profile['name'] = 'pre-restore';
        $profile['mode'] = 'prod';
        $profile['masking'] = ['standard' => false, 'rules' => []];
        if (empty($profile['storage_path'])) {
            $profile['storage_path'] = isset($config['storage_path']) ? $config['storage_path'] : '';
        }
        $safetyConfig['profile'] = $profile;
        return $safetyConfig;
    }

    private function safetyPassword(array $config)
    {
        $encryption = isset($config['profile']['encryption']) ? $config['profile']['encryption'] : [];

        return !empty($encryption['enabled']) ? (string) $encryption['password'] : null;
    }

    /**
     * Вернуть сайт в состояние до восстановления.
     *
     * @return string Что получилось — для сообщения об ошибке.
     */
    private function rollback($safetyArchive, $password, $scope, $siteRoot, $workspace)
    {
        $name = basename($safetyArchive);
        try {
            $this->progress->stage('Возврат к страховочной копии');
            $target = $workspace . DIRECTORY_SEPARATOR . 'rollback';
            if (!mkdir($target, 0700)) {
                throw new RuntimeException('не создан рабочий каталог');
            }
            $info = $this->reader->extract($safetyArchive, $target, $password);
            if ($scope === 'all' || $scope === 'files') {
                (new FileRestorer())->restore($info['site_path'], $siteRoot, new NullProgress());
            }
            if ($scope === 'all' || $scope === 'database') {
                $this->platform->database()->keepAlive();
                (new DatabaseImporter($this->platform->database()))->import($info['database_path']);
            }

            return 'Сайт возвращён к состоянию до восстановления из страховочной копии ' . $name . '.';
        } catch (\Throwable $e) {
            return 'Вернуть прежнее состояние автоматически не удалось (' . $e->getMessage()
                . '). Восстановите сайт из страховочной копии ' . $name . '.';
        }
    }

    /**
     * Страховочные копии своей плановой ротации не имеют: их чистит следующее
     * успешное восстановление.
     */
    private function rotateSafetyBackups(array $config, $storagePath, array $protected)
    {
        (new RetentionPolicy())->cleanup(
            $storagePath,
            'pre-restore',
            isset($config['retention']['days']) ? (int) $config['retention']['days'] : 30,
            isset($config['retention']['count']) ? (int) $config['retention']['count'] : 10,
            $this->platform->now(),
            $protected
        );
    }

    private function assertCompatible(array $info)
    {
        $sourceMajor = $this->majorVersion(isset($info['manifest']['modx_version']) ? $info['manifest']['modx_version'] : '');
        $targetMajor = $this->majorVersion($this->platform->getPlatformVersion());
        if ($sourceMajor && $targetMajor && $sourceMajor !== $targetMajor) {
            throw new RuntimeException('Архив создан для другой основной версии MODX.');
        }
    }

    private function saveHistory(array $info, array $report, $started)
    {
        $this->platform->database()->keepAlive();
        $runId = $this->platform->runs()->start([
            'profile' => isset($info['manifest']['profile']) ? $info['manifest']['profile'] : 'restore',
            'mode' => isset($info['manifest']['mode']) ? $info['manifest']['mode'] : 'restore',
            'status' => 'running',
            'storage_path' => dirname($info['archive_path']),
            'startedon' => $started,
        ]);
        if (!$runId || !$this->platform->runs()->finish($runId, [
            'status' => $report['status'],
            'archive_path' => $info['archive_path'],
            'archive_size' => filesize($info['archive_path']) ?: 0,
            'archive_checksum' => $info['archive_checksum'],
            'manifest_json' => $info['manifest'],
            'report_json' => $report,
            'completedon' => $this->platform->now(),
        ])) {
            $this->platform->log('error', 'Восстановление завершено, но запись истории не сохранена.', [
                'archive' => $info['archive_name'],
            ]);
        }
    }

    private function majorVersion($version)
    {
        return preg_match('/^(\d+)/', (string)$version, $match) ? (int)$match[1] : 0;
    }
}
