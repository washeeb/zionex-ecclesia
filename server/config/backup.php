<?php

// Backups (part 12b, owner 2026-12-12: free). The engine is the platform's (ZionEX\Platform\Backup), as in the Suite.
return [
    // Encrypts every backup. Without it no backup can be restored: keep a written copy away from the server
    // (php artisan zoe:backup:key makes one).
    'passphrase' => env('BACKUP_PASSPHRASE', ''),

    // The folder holding PostgreSQL's pg_dump, pg_restore and psql (empty = they are on the PATH).
    'pg_bin' => env('BACKUP_PG_BIN', ''),

    // When the daily backup runs (server time, HH:MM), and how many stay on the server.
    'time' => env('BACKUP_TIME', '02:00'),
    'keep_local' => max(1, (int) env('BACKUP_KEEP_LOCAL', 7)),

    // Where the server keeps them (inside storage, never served to the web), and the work folder while one is made.
    'local_dir' => env('BACKUP_DIR', storage_path('app/backups')),
];
