<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Database backups (php artisan db:backup, nightly in routes/console.php)
    |--------------------------------------------------------------------------
    |
    | disk: the filesystem disk the gzipped dumps are written to. Point it at
    | storage off this server, such as the "s3" disk with Oracle Object
    | Storage, Cloudflare R2 or Backblaze B2 (see deploy/README.md): a backup
    | on the same machine is gone with the machine. "local" keeps them in
    | storage/app/private/backups, which only protects against mistakes.
    |
    */

    'disk' => env('BACKUP_DISK', 'local'),

    'path' => env('BACKUP_PATH', 'backups'),

    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),

    // mysqldump, or mariadb-dump where that is what the image ships.
    'dump_binary' => env('BACKUP_DUMP_BINARY', 'mysqldump'),

];
