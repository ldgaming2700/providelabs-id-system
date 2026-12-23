<?php
namespace App\Services\ProvidelabsBackup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use ZipArchive;

final class BackupBuilder
{
    private int $bytes = 0;
    private int $files = 0;

    public function check(bool $full = true): string
    {
        $driver = DB::connection()->getDriverName();
        $this->binary($driver);
        if ($full && (!class_exists(ZipArchive::class)
            || !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true))) {
            throw new BackupException('PHP zip/libzip with AES-256 encryption is required.');
        }
        if (config('providelabs-backup.max_bytes') < 1048576 || config('providelabs-backup.max_files') < 1
            || config('providelabs-backup.retention_days') < 1 || config('providelabs-backup.retention_days') > 90) {
            throw new BackupException('Invalid backup size, file count or retention configuration.');
        }
        return $driver;
    }

    private function binary(string $driver): string
    {
        $key = match ($driver) {
            'mysql' => 'mysql_binary', 'mariadb' => 'mariadb_binary',
            'pgsql' => 'pg_binary', 'sqlite' => 'sqlite_binary',
            default => throw new BackupException('Unsupported database driver. Use MySQL, MariaDB, PostgreSQL or file SQLite.'),
        };
        $name = config('providelabs-backup.'.$key);
        $path = is_string($name) ? (new ExecutableFinder())->find($name) : null;
        if (!$path && is_string($name) && str_starts_with($name, '/') && is_file($name) && is_executable($name)) {
            $path = $name;
        }
        if (!$path) {
            throw new BackupException('Database export client is missing from worker runtime ('.$key.').');
        }
        return $path;
    }

    public function dump(string $dir): string
    {
        $driver = $this->check(false);
        $binary = $this->binary($driver);
        $c = DB::connection()->getConfig();
        $db = (string) ($c['database'] ?? '');
        $env = [];
        $optionFile = null;
        if ($driver === 'sqlite') {
            if (!is_file($db) || !is_readable($db)) {
                throw new BackupException('SQLite must be an accessible file, not in-memory.');
            }
            $argv = [$binary, '-batch', '-readonly', realpath($db), '.dump'];
        } else {
            if ($db === '' || str_starts_with($db, '-') || !is_string($c['host'] ?? null)) {
                throw new BackupException('A single database host and valid database name are required.');
            }
            $host = $c['host'];
            $port = (string) ($c['port'] ?? ($driver === 'pgsql' ? 5432 : 3306));
            $user = (string) ($c['username'] ?? '');
            $secret = (string) ($c['password'] ?? '');
            if ($driver === 'pgsql') {
                if (app()->environment('production') && !in_array(config('providelabs-backup.pg_sslmode'), ['verify-full','verify-ca','require'], true)) {
                    throw new BackupException('PostgreSQL TLS is required in production.');
                }
                $env = ['PGPASSWORD' => $secret, 'PGSSLMODE' => config('providelabs-backup.pg_sslmode'), 'PGSERVICE' => false];
                if (!empty($c['sslrootcert'])) {
                    $env['PGSSLROOTCERT'] = $c['sslrootcert'];
                }
                $argv = [$binary, '--no-password', '--format=plain', '--no-owner', '--no-privileges',
                    '--host='.$host, '--port='.$port, '--username='.$user, '--dbname='.$db];
            } else {
                // Credentials are in a mode-0600 temporary option file, never command arguments.
                $quote = static fn (string $s) => '"'.strtr($s, ["\\" => "\\\\", '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']).'"';
                $optionFile = $dir.'/client.cnf';
                $opts = "[client]\n";
                foreach (['host'=>$host,'port'=>$port,'user'=>$user,'password'=>$secret] as $k=>$v) {
                    $opts .= $k.'='.$quote($v)."\n";
                }
                if (!empty($c['unix_socket'])) {
                    $opts .= 'socket='.$quote($c['unix_socket'])."\n";
                }
                if (file_put_contents($optionFile, $opts, LOCK_EX) === false || !chmod($optionFile, 0600)) {
                    throw new BackupException('Cannot write private database client configuration.');
                }
                $mode = config('providelabs-backup.mysql_ssl_mode', 'VERIFY_IDENTITY');
                if (!in_array($mode, ['DISABLED','REQUIRED','VERIFY_CA','VERIFY_IDENTITY'], true)
                    || (app()->environment('production') && $mode === 'DISABLED')) {
                    throw new BackupException('Invalid MySQL TLS configuration.');
                }
                $argv = [$binary, '--defaults-file='.$optionFile, '--single-transaction', '--quick', '--skip-lock-tables',
                    '--no-tablespaces', '--hex-blob', '--routines', '--events', '--triggers'];
                if ($driver === 'mysql') {
                    $argv[] = '--set-gtid-purged=OFF';
                    $argv[] = '--ssl-mode='.$mode;
                } elseif ($mode !== 'DISABLED') {
                    $argv[] = '--ssl';
                    if (in_array($mode, ['VERIFY_CA','VERIFY_IDENTITY'], true)) {
                        $argv[] = '--ssl-verify-server-cert';
                    }
                }
                if ($ca = config('providelabs-backup.mysql_ssl_ca')) {
                    $argv[] = '--ssl-ca='.$ca;
                }
                $argv[] = $db;
            }
        }
        $path = $dir.'/database.sql';
        $handle = fopen($path, 'xb');
        if (!$handle) { throw new BackupException('Cannot create temporary SQL file.'); }
        chmod($path, 0600);
        $process = new Process($argv, null, $env);
        $process->setTimeout(600);
        try {
            $process->run(function ($type, $chunk) use ($handle, $process) {
                if ($type === Process::OUT) {
                    $this->charge(strlen($chunk));
                    if (fwrite($handle, $chunk) !== strlen($chunk)) {
                        throw new BackupException('Insufficient temporary disk space.');
                    }
                }
                // Avoid keeping SQL output or raw database errors in memory/logs.
                $process->clearOutput();
                $process->clearErrorOutput();
            });
            if (!$process->isSuccessful() || $this->bytes === 0) {
                throw new BackupException('Database export failed. Check client/server versions, TLS and dump privileges.');
            }
        } finally {
            if ($process->isRunning()) { $process->stop(1); }
            fclose($handle);
            if ($optionFile) { @unlink($optionFile); }
        }
        return $path;
    }

    private function charge(int $n): void
    {
        $this->bytes += $n;
        if ($this->bytes > config('providelabs-backup.max_bytes')) {
            throw new BackupException('Backup exceeds configured input size limit.');
        }
    }

    private function safePath(string $p): string
    {
        if ($p === '' || str_starts_with($p, '/') || str_contains($p, '\\') || preg_match('/[\x00-\x1F\x7F]/', $p)
            || array_intersect(explode('/', $p), ['.', '..', ''])) {
            throw new BackupException('Unsafe or invalid source path in database.');
        }
        return $p;
    }

    private function add(ZipArchive $zip, string $source, string $name, string $password): array
    {
        if (++$this->files > config('providelabs-backup.max_files')) {
            throw new BackupException('Backup exceeds configured file count limit.');
        }
        if (!$zip->addFile($source, $name) || !$zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)) {
            throw new BackupException('Unable to encrypt ZIP entry.');
        }
        $hash = hash_file('sha256', $source);
        if ($hash === false) { throw new BackupException('Cannot checksum backup entry.'); }
        return ['entry' => $name, 'bytes' => filesize($source), 'sha256' => $hash];
    }

    public function full(string $dir, string $sql, #[\SensitiveParameter] string $password): string
    {
        $this->check();
        $zip = new ZipArchive();
        $path = $dir.'/backup.zip';
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new BackupException('Cannot create backup archive.');
        }
        $manifest = ['format'=>1, 'created_at'=>now()->toIso8601String(), 'driver'=>DB::connection()->getDriverName(),
            'database'=>$this->add($zip, $sql, 'database.sql', $password), 'photos'=>[], 'templates'=>[]];
        try {
            $diskName = config('providelabs-backup.photo_disk');
            $disk = Storage::disk($diskName);
            // Referenced photos only: do not copy other private storage objects or credentials.
            foreach (DB::table('cardholders')->whereNotNull('photo_path')->where('photo_path', '<>', '')
                ->select('photo_path')->distinct()->orderBy('photo_path')->cursor() as $row) {
                $original = $this->safePath($row->photo_path);
                $name = sprintf('photos/%06d.bin', count($manifest['photos']) + 1);
                $local = $dir.'/photo-'.count($manifest['photos']);
                $stream = $disk->readStream($original);
                if (!is_resource($stream)) { throw new BackupException('A referenced photo could not be read; full backup was not published.'); }
                $out = fopen($local, 'xb');
                if (!$out) { fclose($stream); throw new BackupException('Cannot stage photo.'); }
                chmod($local, 0600);
                try {
                    while (!feof($stream)) {
                        $chunk = fread($stream, 1048576);
                        if ($chunk === false || ($chunk === '' && !feof($stream))) {
                            throw new BackupException('Photo read failed.');
                        }
                        $this->charge(strlen($chunk));
                        if (fwrite($out, $chunk) !== strlen($chunk)) { throw new BackupException('Cannot stage photo.'); }
                    }
                } finally { fclose($stream); fclose($out); }
                $manifest['photos'][] = $this->add($zip, $local, $name, $password) + ['path'=>$original, 'disk'=>$diskName];
            }
            $root = public_path('assets/card-templates');
            if (!is_dir($root) || is_link($root)) { throw new BackupException('ID template directory missing or unsafe.'); }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isLink() || !$file->isFile()) { throw new BackupException('Unsafe template file.'); }
                $relative = $this->safePath(substr($file->getPathname(), strlen($root)+1));
                $size = $file->getSize();
                $this->charge($size);
                $local = $dir.'/template-'.count($manifest['templates']);
                if (!copy($file->getPathname(), $local)) { throw new BackupException('Cannot stage template.'); }
                chmod($local, 0600);
                $manifest['templates'][] = $this->add($zip, $local, 'templates/'.$relative, $password) + ['path'=>$relative];
            }
            if (!$manifest['templates']) { throw new BackupException('No ID templates found.'); }
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $this->charge(strlen($json));
            if (!$zip->addFromString('manifest.json', $json) || !$zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256, $password)) {
                throw new BackupException('Cannot encrypt manifest.');
            }
            if (!$zip->close()) { throw new BackupException('Cannot finalize encrypted backup.'); }
            // Verify all entries report AES-256 and can read the encrypted manifest.
            $verify = new ZipArchive();
            if ($verify->open($path) !== true) { throw new BackupException('ZIP verification failed.'); }
            try {
                $verify->setPassword($password);
                for ($i = 0; $i < $verify->numFiles; $i++) {
                    if (($verify->statIndex($i)['encryption_method'] ?? -1) !== ZipArchive::EM_AES_256) {
                        throw new BackupException('ZIP contains an unencrypted entry.');
                    }
                }
                if ($verify->getFromName('manifest.json') !== $json) {
                    throw new BackupException('Encrypted ZIP manifest could not be verified.');
                }
            } finally { $verify->close(); }
        } catch (\Throwable $e) {
            // The private job directory is removed by the caller, including partial archives.
            unset($zip);
            throw $e;
        }
        return $path;
    }
}
