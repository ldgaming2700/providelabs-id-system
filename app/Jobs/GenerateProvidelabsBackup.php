<?php
namespace App\Jobs;

use App\Services\ProvidelabsBackup\BackupBuilder;
use App\Services\ProvidelabsBackup\BackupException;
use App\Services\ProvidelabsBackup\BackupState;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

final class GenerateProvidelabsBackup implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public int $timeout = 900;
    public int $tries = 1;
    public bool $failOnTimeout = true;

    public function __construct(public string $backupId, #[\SensitiveParameter] private ?string $archivePassword) {}

    public function handle(BackupBuilder $builder): void
    {
        $id = $this->backupId;
        $row = BackupState::rows()->where('id', $id)->first();
        if (!$row || !BackupState::rows()->where('id', $id)->where('status', 'queued')->update([
            'status'=>'running', 'updated_at'=>now(),
        ])) { return; }

        $dir = BackupState::workRoot().'/'.$id;
        try {
            BackupState::event($id, $row->requested_by, 'started');
            if (!config('providelabs-backup.enabled') || ($row->kind === 'sql' && !config('providelabs-backup.allow_plain_sql'))
                || DB::table('users')->where('id', $row->requested_by)->value('role') !== 'admin') {
                throw new BackupException('Backup no longer authorized or enabled.');
            }
            BackupState::queueCheck();
            BackupState::checkDisk($row->disk);
            $builder->check($row->kind === 'full');
            File::ensureDirectoryExists(BackupState::workRoot(), 0700, true);
            if (is_link(BackupState::workRoot()) || !mkdir($dir, 0700)) { throw new BackupException('Cannot create private staging directory.'); }
            $sql = $builder->dump($dir);
            $output = $row->kind === 'full'
                ? $builder->full($dir, $sql, $this->archivePassword ?? throw new BackupException('Missing ZIP password.'))
                : $sql;
            $bytes = filesize($output);
            $hash = hash_file('sha256', $output);
            if (!$bytes || !$hash) { throw new BackupException('Backup output checksum failed.'); }
            $disk = Storage::disk($row->disk);
            $stream = fopen($output, 'rb');
            if (!$stream) { throw new BackupException('Cannot open finished backup.'); }
            try {
                if (!$disk->put($row->object_path, $stream, ['visibility'=>'private'])) {
                    throw new BackupException('Backup storage write failed.');
                }
            } finally { fclose($stream); }
            if ($disk->size($row->object_path) !== $bytes) { throw new BackupException('Remote backup size verification failed.'); }
            DB::transaction(function () use ($id, $row, $bytes, $hash) {
                if (!BackupState::rows()->where('id', $id)->where('status', 'running')->update([
                    'status'=>'ready', 'bytes'=>$bytes, 'sha256'=>$hash,
                    'expires_at'=>now()->addDays(config('providelabs-backup.retention_days')), 'updated_at'=>now(),
                ])) { throw new BackupException('Backup state changed during job.'); }
                BackupState::event($id, $row->requested_by, 'completed');
            });
        } catch (\Throwable $e) {
            // Never log raw DB command output, exception context, storage credentials or passphrases.
            $this->markFailed($e instanceof BackupException ? $e->getMessage() : 'Backup failed during database, file or storage processing.');
        } finally {
            $this->archivePassword = null;
            if (is_dir($dir) && !is_link($dir)) { File::deleteDirectory($dir); }
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $this->markFailed('Worker terminated or timed out.');
    }

    private function markFailed(string $reason): void
    {
        $row = BackupState::rows()->where('id', $this->backupId)->first();
        if (!$row || !BackupState::rows()->where('id', $row->id)->whereIn('status', ['queued','running'])->update([
            'status'=>'failed','failure'=>$reason,'updated_at'=>now(),
        ])) { return; }
        try { Storage::disk($row->disk)->delete($row->object_path); } catch (\Throwable $ignored) {}
        BackupState::event($row->id, $row->requested_by, 'failed');
    }
}
