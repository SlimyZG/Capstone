<?php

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

    /*
    |--------------------------------------------------------------------------
    | Concern Attachments Storage Disk
    |--------------------------------------------------------------------------
    |
    | Defines the private disk used to store and stream student concern
    | attachments. Defaults to 'local' for backward compatibility and can be
    | set to 'attachments' (backed by CONCERN_ATTACHMENTS_ROOT or a mounted
    | Railway Volume via RAILWAY_VOLUME_MOUNT_PATH) for persistent durability.
    |
    */
    'attachments_disk' => env('CONCERN_ATTACHMENTS_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | CAD Approval Document Storage Disk
    |--------------------------------------------------------------------------
    |
    | Defines the disk used to store and retrieve confidential signed CAD
    | documents. Defaults to 'local' (private app storage) and can be set
    | to 's3' or another cloud disk for persistent durability on Railway.
    |
    */
    'cad_disk' => env('CAD_DOCUMENT_DISK', 'local'),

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
            'root' => env('LOCAL_STORAGE_ROOT')
                ?: (env('RAILWAY_VOLUME_MOUNT_PATH')
                    ? rtrim(env('RAILWAY_VOLUME_MOUNT_PATH'), '/\\').'/private'
                    : storage_path('app/private')),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'attachments' => [
            'driver' => 'local',
            'root' => env('CONCERN_ATTACHMENTS_ROOT')
                ?: (env('RAILWAY_VOLUME_MOUNT_PATH')
                    ? rtrim(env('RAILWAY_VOLUME_MOUNT_PATH'), '/\\').'/concern-attachments'
                    : storage_path('app/private')),
            'serve' => true,
            'throw' => false,
            'report' => false,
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
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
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
