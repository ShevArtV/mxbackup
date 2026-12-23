<?php

namespace MxBackup\Core\Report;

use MxBackup\Core\Contract\RunRepositoryInterface;
use MxBackup\Core\Storage\RunLock;

/**
 * Процесс, убитый извне, не успевает закрыть свою запись истории. Живой прогон
 * держит блокировку каталога хранения, поэтому запись без неё — оборванная.
 */
final class InterruptedRuns
{
    const MESSAGE = 'Прогон прерван: процесс завершился, не закончив работу (или запись восстановлена из копии).';

    private $runs;

    public function __construct(RunRepositoryInterface $runs)
    {
        $this->runs = $runs;
    }

    /** Закрыть записи каталога. Вызывать, удерживая его блокировку. */
    public function closeLocked($storagePath, $now)
    {
        $closed = 0;
        foreach ($this->runs->unfinished() as $run) {
            if (rtrim((string) $run['storage_path'], DIRECTORY_SEPARATOR) !== rtrim($storagePath, DIRECTORY_SEPARATOR)) {
                continue;
            }
            $closed += $this->runs->finish((int) $run['id'], [
                'status' => 'error',
                'error' => self::MESSAGE,
                'completedon' => $now,
            ]) ? 1 : 0;
        }

        return $closed;
    }

    /** Закрыть оборванные записи всех каталогов, не мешая живым прогонам. */
    public function close($now, $ttlMinutes)
    {
        $started = [];
        foreach ($this->runs->unfinished() as $run) {
            $path = (string) $run['storage_path'];
            $started[$path] = max(isset($started[$path]) ? $started[$path] : 0, (int) $run['startedon']);
        }
        $closed = 0;
        foreach ($started as $path => $startedAt) {
            $lock = new RunLock();
            $free = $lock->probe($path);
            // Блокировку не проверить (нет прав, другой сервер) — судим по сроку.
            if ($free === null) {
                $free = $ttlMinutes > 0 && $startedAt + $ttlMinutes * 60 < $now;
            }
            if ($free) {
                $closed += $this->closeLocked($path, $now);
            }
            $lock->release();
        }

        return $closed;
    }
}
