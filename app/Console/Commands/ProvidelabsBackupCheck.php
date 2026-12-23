<?php
namespace App\Console\Commands;

use App\Services\ProvidelabsBackup\BackupBuilder;
use App\Services\ProvidelabsBackup\BackupState;
use App\Services\ProvidelabsBackup\BackupException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class ProvidelabsBackupCheck extends Command
{
    protected $signature = 'providelabs:backup-check {--probe-dump : Run a real SQL export, then erase it}';
    protected $description = 'Check backup worker compatibility without exposing credentials';

    public function handle(BackupBuilder $builder): int
    {
        $dir = null;
        $object = null;
        $disk = null;
        $result = self::SUCCESS;
        try {
            BackupState::queueCheck();
            if (!extension_loaded('pcntl')) { throw new BackupException('PCNTL extension required on worker for enforced job timeouts.'); }
            $queue = config('queue.connections.'.config('providelabs-backup.queue_connection'));
            if (($queue['driver'] ?? '') === 'database') {
                DB::connection($queue['connection'] ?? null)->table($queue['table'])->limit(1)->get();
            }
            $driver = $builder->check();
            DB::connection()->getPdo();
            BackupState::checkDisk(config('providelabs-backup.disk'));
            $disk = Storage::disk(config('providelabs-backup.disk'));
            $object = config('providelabs-backup.prefix').'/probe-'.Str::uuid();
            if (!$disk->put($object, 'backup-check', ['visibility'=>'private']) || $disk->get($object) !== 'backup-check') {
                throw new BackupException('Private backup disk probe failed.');
            }
            if (!is_dir(public_path('assets/card-templates'))) { throw new BackupException('Card template directory not found.'); }
            $photos = Storage::disk(config('providelabs-backup.photo_disk'));
            $sample = DB::table('cardholders')->whereNotNull('photo_path')->where('photo_path','<>','')->value('photo_path');
            if ($sample && !$photos->exists($sample)) { throw new BackupException('Sample referenced photo not found on configured photo disk.'); }
            File::ensureDirectoryExists(BackupState::workRoot(), 0700, true);
            if (is_link(BackupState::workRoot())) { throw new BackupException('Unexpected staging directory symlink.'); }
            $dir = BackupState::workRoot().'/check-'.Str::uuid();
            if (!mkdir($dir, 0700)) { throw new BackupException('Cannot create private staging directory.'); }
            $probe = new \ZipArchive();
            $probeFile = $dir.'/probe.zip';
            if ($probe->open($probeFile, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
                throw new BackupException('ZIP probe could not create a temporary archive.');
            }
            $pass = bin2hex(random_bytes(24));
            if (!$probe->addFromString('probe.txt', 'probe')
                || !$probe->setEncryptionName('probe.txt', \ZipArchive::EM_AES_256, $pass)
                || !$probe->close()) { throw new BackupException('ZIP AES write probe failed.'); }
            $read = new \ZipArchive();
            if ($read->open($probeFile) !== true) { throw new BackupException('ZIP AES open probe failed.'); }
            try {
                $read->setPassword($pass);
                if (($read->statIndex(0)['encryption_method'] ?? -1) !== \ZipArchive::EM_AES_256
                    || $read->getFromName('probe.txt') !== 'probe') { throw new BackupException('ZIP AES read probe failed.'); }
            } finally { $read->close(); }
            if ($this->option('probe-dump')) {
                $file = $builder->dump($dir);
                $this->info('SQL probe completed ('.filesize($file).' bytes); temporary file will be removed.');
            }
            $this->info('PASS: '.$driver.' client found; DB connection, AES ZIP, storage and queue settings checked.');
            $this->warn('This does not verify worker execution, bucket access policy, every photo or available runtime disk space.');
        } catch (\Throwable $e) {
            $this->error($e instanceof BackupException ? $e->getMessage() : 'Compatibility check failed; inspect configuration without exposing secrets.');
            $result = self::FAILURE;
        } finally {
            if ($dir && is_dir($dir)) { File::deleteDirectory($dir); }
            if ($object && $disk) {
                try {
                    if (!$disk->delete($object) && $disk->exists($object)) { throw new \RuntimeException(); }
                } catch (\Throwable $ignored) { $this->error('Probe cleanup failed; remove probe object privately.'); $result = self::FAILURE; }
            }
        }
        return $result;
    }
}
