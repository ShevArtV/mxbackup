<?php

require_once dirname(__DIR__) . '/access.php';

class mxBackupRunGetProcessor extends modObjectGetProcessor
{
    public $classKey='mxBackupRun'; public $languageTopics=['mxbackup:default']; public $objectType='mxbackup_run';
    public function checkPermissions(){return mxBackupAccess::allowed($this->modx, 'mxbackup_view');}
}
return 'mxBackupRunGetProcessor';
