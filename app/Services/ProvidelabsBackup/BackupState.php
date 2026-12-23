<?php
namespace App\Services\ProvidelabsBackup;

use Illuminate\Support\Facades\DB;

final class BackupState
{
    public static function rows()
    {
        return DB::table('providelabs_backups');
    }

    public static function event(?string $id, ?int $user, string $action): void
    {
        DB::table('providelabs_backup_events')->insert([
            'backup_id' => $id, 'user_id' => $user,
            'action' => $action, 'created_at' => now(),
        ]);
    }

    public static function workRoot(): string
    {
        return storage_path('app/private/providelabs-backup-work');
    }

    public static function checkDisk(string $name): void
    {
        $settings = config("filesystems.disks.{$name}", []);
        $driver = $settings['driver'] ?? '';
        if (!in_array($driver, ['local', 's3'], true)
            || ($settings['visibility'] ?? 'private') === 'public'
            || ($driver === 'local' && (app()->environment('production') || $name !== 'local'
                || !str_starts_with(rtrim((string) ($settings['root'] ?? ''), '/').'/', storage_path('app/private').'/')))) {
            throw new BackupException('Use a private S3 disk in production; local disk must be storage/app/private for development.');
        }
    }

    public static function queueCheck(): void
    {
        $connection = config('providelabs-backup.queue_connection');
        $settings = config("queue.connections.{$connection}", []);
        if (!in_array($settings['driver'] ?? '', ['database', 'redis'], true)
            || (int) ($settings['retry_after'] ?? 0) <= 900) {
            throw new BackupException('Configure a database or Redis queue connection with retry_after greater than 900 seconds.');
        }
    }
}
