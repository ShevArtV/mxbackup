<?php

namespace MxBackup\Core\Report;

final class RunReport
{
    private $startedAt;
    private $completedAt = 0;
    private $status = 'running';
    private $warnings = [];
    private $errors = [];
    private $notices = [];
    private $stats = [];
    private $shortfall = false;
    private $paths;

    public function __construct($startedAt)
    {
        $this->startedAt = (int)$startedAt;
    }

    /** С этого места отчёт отдаёт пути относительно сайта и хранилища. */
    public function shorten(PathShortener $paths)
    {
        $this->paths = $paths;
    }

    public function shortened($message)
    {
        return $this->paths ? $this->paths->apply((string) $message) : (string) $message;
    }

    /** Копия неполна или не доставлена: от этого зависит код возврата CLI. */
    public function warning($message)
    {
        $this->warnings[] = (string)$message;
        $this->shortfall = true;
    }

    /** Требует внимания, но сама копия полна и доставлена. */
    public function advice($message)
    {
        $this->warnings[] = (string)$message;
    }

    /**
     * К сведению: на полноту и доставку копии не влияет, статус не меняет.
     */
    public function notice($message)
    {
        $this->notices[] = (string)$message;
    }

    public function error($message)
    {
        $this->errors[] = (string)$message;
        $this->status = 'error';
    }

    public function set($key, $value)
    {
        $this->stats[$key] = $value;
    }

    public function complete($timestamp)
    {
        $this->completedAt = (int)$timestamp;
        if ($this->status !== 'error') {
            $this->status = $this->warnings ? 'warning' : 'success';
        }
    }

    public function cancel($timestamp)
    {
        $this->completedAt = (int) $timestamp;
        $this->status = 'cancelled';
    }

    public function toArray()
    {
        $report = [
            'status' => $this->status,
            'startedon' => $this->startedAt,
            'completedon' => $this->completedAt,
            'warnings' => $this->warnings,
            'shortfall' => $this->shortfall,
            'notices' => $this->notices,
            'errors' => $this->errors,
            'stats' => $this->stats,
        ];

        return $this->paths ? $this->paths->apply($report) : $report;
    }
}
