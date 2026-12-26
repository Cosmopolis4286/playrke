<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
     * Conexión de StartBingoDrawJob. Por defecto la dedicada 'bingo-draw'
     * (retry_after = duración máxima de un sorteo): con la conexión general
     * (retry_after 90 s) el trabajo de un sorteo en curso volvía a quedar
     * disponible a los 90 s y otro worker lo tomaba. En pruebas, 'sync'.
     */
    'bingo_draw_connection' => env('BINGO_DRAW_QUEUE_CONNECTION', 'bingo-draw'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis", "null"
    |
    */

    'connections' => [
        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 90),
            'after_commit' => false,
        ],

        // Cola dedicada para el sorteo de bingo. retry_after debe ser mayor que
        // la duración máxima del sorteo más los reintentos de broadcast:
        // 75 × 30 s de fichas + hasta 77 × 30 s de backoff = 4560 s.
        // Usamos 5400 s para evitar que otro worker reclame el job activo.
        // Con retry_after < duración real del job, Laravel reencola el job mientras
        // el worker sigue vivo, generando dos instancias paralelas del sorteo.
        //
        // BINGO_DRAW_QUEUE_DRIVER=redis mueve esta cola a Redis (como el resto en producción): evita el
        // sondeo de la tabla `jobs` por cada worker y el reclamo con UPDATE ... lock. Es opcional y el
        // valor por defecto sigue siendo `database`: cambiarlo deja huérfanos los jobs ya encolados, así
        // que debe hacerse sin sorteos pendientes (ver docs/operations).
        'bingo-draw' => env('BINGO_DRAW_QUEUE_DRIVER', 'database') === 'redis'
            ? [
                'driver' => 'redis',
                'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
                'queue' => 'bingo-draw',
                'retry_after' => (int) env('BINGO_DRAW_QUEUE_RETRY_AFTER', 5400),
                'block_for' => null,
                'after_commit' => false,
            ]
            : [
                'driver' => 'database',
                'connection' => env('DB_QUEUE_CONNECTION'),
                'table' => env('DB_QUEUE_TABLE', 'jobs'),
                'queue' => 'bingo-draw',
                'retry_after' => (int) env('BINGO_DRAW_QUEUE_RETRY_AFTER', 5400),
                'after_commit' => false,
            ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            // Debe ser MAYOR que el --timeout de los workers de docker-compose.prod.yml (600 s el de la cola general):
            // con menos, un trabajo largo se entregaba a un segundo worker mientras el primero seguía con él.
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 720),
            'block_for' => null,
            'after_commit' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],
];
