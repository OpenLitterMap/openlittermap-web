<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application. Just store away!
    |
    */

    'default' => env('FILESYSTEM_DRIVER', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Default Cloud Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Many applications store files both locally and in the cloud. For this
    | reason, you may specify a default "cloud" driver here. This driver
    | will be bound as the Cloud disk implementation in the container.
    |
    */

    'cloud' => env('FILESYSTEM_CLOUD', 's3'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Here you may configure as many filesystem "disks" as you wish, and you
    | may even configure multiple disks of the same driver. Defaults have
    | been setup for each driver as an example of the required options.
    |
    | Supported Drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
        ],

        's3' => [
            'driver'   => 's3',
            'key'      => env('AWS_KEY'),
            'secret'   => env('AWS_SECRET'),
            'region'   => env('AWS_REGION'),
            'bucket'   => env('AWS_BUCKET'),
            'url'      => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('MINIO_PATH_STYLE_ENDPOINT', false), // Required for MinIO
        ],

        'logos' => [
            'driver'   => 's3',
            'key'      => env('AWS_KEY'),
            'secret'   => env('AWS_SECRET'),
            'region'   => env('AWS_REGION'),
            'bucket'   => env('AWS_LOGOS_BUCKET', 'openlittermap-logos'),
            'url'      => env('AWS_LOGOS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('MINIO_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'public',
        ],

        'bbox' => [
            'driver'   => 's3',
            'key'      => env('x500_AWS_KEY'),
            'secret'   => env('x500_AWS_SECRET'),
            'region'   => env('x500_AWS_REGION'),
            'bucket'   => env('x500_AWS_BUCKET'),
            'endpoint' => env('x500_AWS_ENDPOINT')
        ],

        // Private bucket for database backups (spatie/laravel-backup). Never public.
        'backups' => [
            'driver'   => 's3',
            'key'      => env('AWS_BACKUP_KEY', env('AWS_KEY')),
            'secret'   => env('AWS_BACKUP_SECRET', env('AWS_SECRET')),
            'region'   => env('AWS_BACKUP_REGION', env('AWS_REGION')),
            'bucket'   => env('AWS_BACKUP_BUCKET'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('MINIO_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            'throw'    => true,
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
