<?php

// Prefer provider-neutral object-storage configuration. Keep AWS_* aliases as
// a backwards-compatible fallback for existing deployments.
$objectStoragePathStyleEndpoint = env('RAVEN23_OBJECT_STORAGE_USE_PATH_STYLE_ENDPOINT');
if ($objectStoragePathStyleEndpoint === null || $objectStoragePathStyleEndpoint === '') {
    $objectStoragePathStyleEndpoint = env('AWS_USE_PATH_STYLE_ENDPOINT', false);
}

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    // Dedicated private object store; it can later point to an S3-compatible disk.
    'private_disk' => env('RAVEN23_PRIVATE_STORAGE_DISK', 'private_media'),
    'private_media_url_ttl_minutes' => min(15, max(1, (int) env('RAVEN23_PRIVATE_MEDIA_URL_TTL_MINUTES', 5))),
    // Zero keeps quotas disabled until an account policy is approved.
    'user_media_quota_bytes' => max(0, (int) env('RAVEN23_USER_MEDIA_QUOTA_BYTES', 0)),
    // Disabled by default until an operator explicitly enables a rehearsal.
    'private_media_migration_journal_enabled' => filter_var(env('RAVEN23_PRIVATE_MEDIA_MIGRATION_JOURNAL_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Orphan cleanup remains disabled unless explicitly enabled by the operator.
    'private_media_orphan_cleanup_enabled' => filter_var(env('RAVEN23_PRIVATE_MEDIA_ORPHAN_CLEANUP_ENABLED', false), FILTER_VALIDATE_BOOL),
    'private_media_orphan_grace_seconds' => max(86400, (int) env('RAVEN23_PRIVATE_MEDIA_ORPHAN_GRACE_SECONDS', 604800)),
    'private_media_orphan_batch_limit' => min(5000, max(1, (int) env('RAVEN23_PRIVATE_MEDIA_ORPHAN_BATCH_LIMIT', 500))),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'private_media' => [
            'driver' => 'local',
            'root' => storage_path('app/private/media'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => true,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('RAVEN23_OBJECT_STORAGE_ACCESS_KEY_ID') ?: env('AWS_ACCESS_KEY_ID'),
            'secret' => env('RAVEN23_OBJECT_STORAGE_SECRET_ACCESS_KEY') ?: env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('RAVEN23_OBJECT_STORAGE_REGION') ?: env('AWS_DEFAULT_REGION'),
            'bucket' => env('RAVEN23_OBJECT_STORAGE_BUCKET') ?: env('AWS_BUCKET'),
            'url' => env('RAVEN23_OBJECT_STORAGE_URL') ?: env('AWS_URL'),
            'endpoint' => env('RAVEN23_OBJECT_STORAGE_ENDPOINT') ?: env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => $objectStoragePathStyleEndpoint,
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
