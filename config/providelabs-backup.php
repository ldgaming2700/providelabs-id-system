<?php

return [
    'enabled' => env('PROVIDELABS_BACKUP_ENABLED', false),
    'disk' => env('PROVIDELABS_BACKUP_DISK', 'local'),
    'prefix' => 'providelabs-private-backups',
    'photo_disk' => env('PROVIDELABS_BACKUP_PHOTO_DISK', env('FILESYSTEM_DISK', 'local')),
    'queue_connection' => env('PROVIDELABS_BACKUP_QUEUE_CONNECTION', 'database'),
    'queue' => 'providelabs-backups',
    'retention_days' => (int) env('PROVIDELABS_BACKUP_RETENTION_DAYS', 7),
    'max_bytes' => (int) env('PROVIDELABS_BACKUP_MAX_BYTES', 536870912),
    'max_files' => (int) env('PROVIDELABS_BACKUP_MAX_FILES', 10000),
    'allow_plain_sql' => env('PROVIDELABS_BACKUP_ALLOW_SQL', false),
    'mysql_binary' => env('PROVIDELABS_BACKUP_MYSQL_BINARY', 'mysqldump'),
    'mariadb_binary' => env('PROVIDELABS_BACKUP_MARIADB_BINARY', 'mariadb-dump'),
    'pg_binary' => env('PROVIDELABS_BACKUP_PG_BINARY', 'pg_dump'),
    'sqlite_binary' => env('PROVIDELABS_BACKUP_SQLITE_BINARY', 'sqlite3'),
    // Optional verified CA bundle for MySQL; leave null to use client defaults.
    'mysql_ssl_mode' => env('PROVIDELABS_BACKUP_MYSQL_SSL_MODE', 'VERIFY_IDENTITY'),
    'mysql_ssl_ca' => env('PROVIDELABS_BACKUP_MYSQL_SSL_CA'),
    'pg_sslmode' => env('PROVIDELABS_BACKUP_PG_SSLMODE', 'verify-full'),
];
