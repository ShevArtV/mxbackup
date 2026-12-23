<?php

require_once dirname(__DIR__) . '/access.php';

class mxBackupRunCreateProcessor extends modProcessor
{
    public function checkPermissions(){return mxBackupAccess::allowed($this->modx, 'mxbackup_run');}
    public function process(){
        set_time_limit(0);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $corePath=$this->modx->getOption('mxbackup.core_path',null,MODX_CORE_PATH.'components/mxbackup/');require_once $corePath.'autoload.php';
        try{
            $config=\MxBackup\Bootstrap::config($this->modx,['profile'=>(string)$this->getProperty('profile','prod')]);
            $result=\MxBackup\Bootstrap::runner($this->modx)->run($config,(bool)$this->getProperty('dry_run',false));
            $report=$result->getReport();
            $message=$result->getArchivePath()?('Архив: '.basename($result->getArchivePath())):'Dry-run завершён.';
            return $this->success($message,['archive'=>basename((string)$result->getArchivePath()),'report'=>$report]);
        }catch(\MxBackup\Core\Control\BackupCancelledException $e){return $this->success($e->getMessage(),['cancelled'=>true]);}
        catch(Throwable $e){return $this->failure(\MxBackup\Bootstrap::withoutPaths($this->modx, $e->getMessage()));}
    }
}
return 'mxBackupRunCreateProcessor';
