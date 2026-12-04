<?php

return [
    'binary' => env('DB_BACKUP_BINARY', 'mysqldump'),
    'password' => env('DB_BACKUP_ZIP_PASSWORD', ''),
    'keep' => (int) env('DB_BACKUP_KEEP', 7),
    'max_mail_mb' => (int) env('DB_BACKUP_MAX_MAIL_MB', 18),
];
