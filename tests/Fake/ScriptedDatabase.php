<?php

namespace MxBackup\Tests\Fake;

use MxBackup\Core\Contract\DatabaseAdapterInterface;

/** Отвечает на запросы заготовленными строками: ключ — часть текста запроса. */
final class ScriptedDatabase implements DatabaseAdapterInterface
{
    private $answers;

    public function __construct(array $answers)
    {
        $this->answers = $answers;
    }

    public function select($sql)
    {
        foreach ($this->answers as $part => $rows) {
            if (strpos($sql, (string) $part) !== false) {
                return $rows;
            }
        }
        return [];
    }

    public function keepAlive() {}
    public function listTables() { return []; }
    public function getCreateTableSql($table) { return ''; }
    public function describeTable($table) { return []; }
    public function iterateRows($table, $batchSize) { return []; }
    public function quote($value) { return "'" . $value . "'"; }
    public function beginConsistentSnapshot() {}
    public function finishConsistentSnapshot($commit = true) {}
    public function isTransactional($table) { return true; }
    public function executeRestoreStatement($sql) { return 0; }
}
