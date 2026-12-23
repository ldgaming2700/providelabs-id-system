<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateProvidelabsBackup;
use App\Services\ProvidelabsBackup\BackupException;
use App\Services\ProvidelabsBackup\BackupState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DatabaseBackupController extends Controller
{
    private function admin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403);
        abort_unless(config('providelabs-backup.enabled'), 503, 'Backup module disabled.');
    }

    private function confirmPassword(Request $request, ?string $backup = null): void
    {
        $request->validate(['current_password' => ['required', 'string', 'max:1024']]);
        if (!Hash::check($request->input('current_password'), $request->user()->getAuthPassword())) {
            BackupState::event($backup, $request->user()->id, 'password_rejected');
            throw ValidationException::withMessages(['current_password' => 'Incorrect account password.']);
        }
    }

    public function index(Request $request)
    {
        $this->admin($request);
        return response()->view('admin.backups.index', [
            'backups' => BackupState::rows()->orderByDesc('created_at')->paginate(20),
            'events' => DB::table('providelabs_backup_events')->latest('id')->limit(25)->get(),
            'sqlAllowed' => config('providelabs-backup.allow_plain_sql'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request)
    {
        $this->admin($request);
        $this->confirmPassword($request);
        $data = $request->validate([
            'kind' => ['required', 'in:sql,full'],
            'password' => ['required_if:kind,full', 'nullable', 'string', 'min:16', 'max:128', 'confirmed', 'different:current_password'],
        ]);
        if ($data['kind'] === 'sql' && !config('providelabs-backup.allow_plain_sql')) {
            throw ValidationException::withMessages(['kind' => 'Plain SQL export is disabled by configuration.']);
        }
        try {
            BackupState::queueCheck();
        } catch (BackupException $e) {
            return back()->withErrors(['backup' => $e->getMessage()]);
        }
        $id = (string) Str::uuid();
        $userId = $request->user()->id;
        $kind = $data['kind'];
        $disk = config('providelabs-backup.disk');
        $path = config('providelabs-backup.prefix').'/'.$id.($kind === 'sql' ? '.sql' : '.zip');
        DB::transaction(function () use ($id, $userId, $kind, $disk, $path) {
            // Serialize requests from the same administrator.
            DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            if (BackupState::rows()->where('requested_by', $userId)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['backup' => 'You already have a backup in progress.']);
            }
            BackupState::rows()->insert([
                'id' => $id, 'requested_by' => $userId, 'kind' => $kind, 'status' => 'queued',
                'disk' => $disk, 'object_path' => $path, 'created_at' => now(), 'updated_at' => now(),
            ]);
            BackupState::event($id, $userId, 'requested');
        });
        try {
            GenerateProvidelabsBackup::dispatch($id, $kind === 'full' ? $data['password'] : null)
                ->onConnection(config('providelabs-backup.queue_connection'))
                ->onQueue(config('providelabs-backup.queue'));
        } catch (\Throwable $e) {
            BackupState::rows()->where('id', $id)->where('status', 'queued')->update([
                'status' => 'failed', 'failure' => 'Queue dispatch failed.', 'updated_at' => now(),
            ]);
            BackupState::event($id, $userId, 'dispatch_failed');
            return back()->withErrors(['backup' => 'Queue dispatch failed. Check worker configuration.']);
        }
        return back()->with('success', 'Backup queued. Refresh this page to check progress.');
    }

    public function download(Request $request, string $backup)
    {
        $this->admin($request);
        $this->confirmPassword($request, $backup);
        $row = BackupState::rows()->where('id', $backup)->first();
        abort_unless($row && $row->status === 'ready' && $row->expires_at && now()->lt($row->expires_at), 404);
        abort_if($row->kind === 'sql' && !config('providelabs-backup.allow_plain_sql'), 403);
        try {
            $stream = Storage::disk($row->disk)->readStream($row->object_path);
        } catch (\Throwable $e) {
            abort(503, 'Backup storage unavailable.');
        }
        abort_unless(is_resource($stream), 404);
        try {
            BackupState::event($backup, $request->user()->id, 'download_started');
        } catch (\Throwable $e) {
            fclose($stream);
            abort(503, 'Audit logging unavailable.');
        }
        $name = 'providelabs-'.$row->id.($row->kind === 'sql' ? '.sql' : '.zip');
        return response()->streamDownload(function () use ($stream) {
            try { fpassthru($stream); } finally { fclose($stream); }
        }, $name, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, string $backup)
    {
        $this->admin($request);
        $this->confirmPassword($request, $backup);
        $row = BackupState::rows()->where('id', $backup)->first();
        abort_unless($row && in_array($row->status, ['ready', 'failed', 'expired', 'delete_failed'], true), 409);
        DB::transaction(function () use ($row, $backup, $request) {
            abort_unless(BackupState::rows()->where('id', $backup)->where('status', $row->status)->update([
                'status' => 'deleting', 'updated_at' => now(),
            ]), 409);
            BackupState::event($backup, $request->user()->id, 'delete_requested');
        });
        try {
            $disk = Storage::disk($row->disk);
            if (!$disk->delete($row->object_path) && $disk->exists($row->object_path)) {
                throw new BackupException('Delete failed.');
            }
        } catch (\Throwable $e) {
            BackupState::rows()->where('id', $backup)->update(['status' => 'delete_failed', 'updated_at' => now()]);
            BackupState::event($backup, $request->user()->id, 'delete_failed');
            return back()->withErrors(['backup' => 'Storage deletion failed. Retry later.']);
        }
        BackupState::rows()->where('id', $backup)->update(['status' => 'deleted', 'updated_at' => now()]);
        BackupState::event($backup, $request->user()->id, 'deleted');
        return back()->with('success', 'Backup deleted. Audit history retained.');
    }
}
