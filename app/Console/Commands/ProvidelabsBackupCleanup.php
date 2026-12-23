<?php
namespace App\Console\Commands;

use App\Services\ProvidelabsBackup\BackupState;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

final class ProvidelabsBackupCleanup extends Command
{
    protected $signature = 'providelabs:backup-cleanup {--objects-only : Skip local staging cleanup}';
    protected $description = 'Expire backups, clean failed artifacts and remove abandoned private staging directories';

    public function handle(): int
    {
        $errors = 0;
        // Job timeout is 15 minutes; allow ample margin before considering a running job abandoned.
        foreach (BackupState::rows()->where(function ($q) {
            $q->where('status','running')->where('updated_at','<',now()->subHours(2));
        })->orWhere(function ($q) {
            $q->where('status','queued')->where('updated_at','<',now()->subDay());
        })->get() as $row) {
            if (BackupState::rows()->where('id',$row->id)->where('status',$row->status)->update([
                'status'=>'failed','failure'=>'Job expired without completion.','updated_at'=>now(),
            ])) { BackupState::event($row->id,$row->requested_by,'job_expired'); }
        }
        foreach (BackupState::rows()->where(function ($q) {
            $q->where('status','ready')->where('expires_at','<=',now());
        })->orWhereIn('status',['failed','delete_failed'])->orWhere(function ($q) {
            $q->whereIn('status',['deleting','purging'])->where('updated_at','<',now()->subHours(2));
        })->get() as $row) {
            if (!BackupState::rows()->where('id',$row->id)->where('status',$row->status)->update([
                'status'=>'purging','updated_at'=>now(),
            ])) { continue; }
            try {
                $disk = Storage::disk($row->disk);
                if (!$disk->delete($row->object_path) && $disk->exists($row->object_path)) { throw new \RuntimeException(); }
                BackupState::rows()->where('id',$row->id)->update([
                    'status'=>$row->status === 'ready' ? 'expired' : ($row->status === 'failed' ? 'failed_cleaned' : 'deleted'),
                    'updated_at'=>now(),
                ]);
                BackupState::event($row->id,null,'retention_cleanup');
            } catch (\Throwable $e) {
                BackupState::rows()->where('id',$row->id)->update(['status'=>'delete_failed','updated_at'=>now()]);
                BackupState::event($row->id,null,'cleanup_failed');
                $errors++;
            }
        }
        if (!$this->option('objects-only') && is_dir(BackupState::workRoot()) && !is_link(BackupState::workRoot())) {
            foreach (File::directories(BackupState::workRoot()) as $dir) {
                if (!is_link($dir) && filemtime($dir) < time()-86400
                    && preg_match('/^(check-)?[a-f0-9-]{36}$/D',basename($dir))) {
                    if (!File::deleteDirectory($dir)) { $errors++; }
                }
            }
        }
        $this->info('Backup cleanup completed. Errors: '.$errors);
        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
