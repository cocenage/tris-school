<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

$sqliteConnection = [
    'driver' => 'sqlite',
    'url' => env('DB_URL'),
    'database' => env('DB_DATABASE', database_path('database.sqlite')),
    'prefix' => '',
    'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
    'busy_timeout' => (int) env('DB_BUSY_TIMEOUT', 5000),
    'journal_mode' => null,
    'synchronous' => null,
];

$queueDatabase = env('DB_QUEUE_DATABASE');
$queueDatabase = is_string($queueDatabase) ? trim($queueDatabase) : $queueDatabase;
$queueDatabaseConfigured = is_string($queueDatabase) && $queueDatabase !== '';
$analyticsDriver = env('DB_ANALYTICS_CONNECTION', 'sqlite');
$analyticsConnection = match ($analyticsDriver) {
    'pgsql' => [
        'driver' => 'pgsql',
        'url' => env('DB_ANALYTICS_URL', env('DB_URL')),
        'host' => env('DB_ANALYTICS_HOST', env('DB_HOST', '127.0.0.1')),
        'port' => env('DB_ANALYTICS_PORT', env('DB_PORT', '5432')),
        'database' => env('DB_ANALYTICS_DATABASE', env('DB_DATABASE', 'laravel')),
        'username' => env('DB_ANALYTICS_USERNAME', env('DB_USERNAME', 'root')),
        'password' => env('DB_ANALYTICS_PASSWORD', env('DB_PASSWORD', '')),
        'charset' => env('DB_ANALYTICS_CHARSET', env('DB_CHARSET', 'utf8')),
        'prefix' => '',
        'prefix_indexes' => true,
        'search_path' => env('DB_ANALYTICS_SEARCH_PATH', 'analytics,public'),
        'sslmode' => env('DB_ANALYTICS_SSLMODE', env('DB_SSLMODE', 'prefer')),
    ],
    'sqlite' => [
        'driver' => 'sqlite',
        'database' => env('DB_ANALYTICS_DATABASE', database_path('telegram_analytics.sqlite')),
        'prefix' => '',
        'foreign_key_constraints' => env('DB_ANALYTICS_FOREIGN_KEYS', false),
        'busy_timeout' => (int) env('DB_ANALYTICS_BUSY_TIMEOUT', env('DB_BUSY_TIMEOUT', 5000)),
        // OI uses short, database-only transactions; acquire the writer
        // reservation before reading to avoid DEFERRED lock-upgrade races.
        'transaction_mode' => 'IMMEDIATE',
    ],
    default => throw new RuntimeException("Unsupported analytics database driver [{$analyticsDriver}]."),
};

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => array_merge($sqliteConnection, [
            'transaction_mode' => 'DEFERRED',
        ]),

        // DatabaseQueue must reserve the SQLite writer before it reads a job.
        // This avoids DEFERRED read-to-write lock upgrades without making
        // application transactions hold a writer lock during external calls.
        'sqlite_queue' => array_merge($sqliteConnection, [
            // An explicit queue path must not be overridden by the primary DB_URL.
            'url' => $queueDatabaseConfigured ? null : $sqliteConnection['url'],
            'database' => $queueDatabaseConfigured ? $queueDatabase : $sqliteConnection['database'],
            'busy_timeout' => (int) env('DB_QUEUE_BUSY_TIMEOUT', env('DB_BUSY_TIMEOUT', 5000)),
            'transaction_mode' => 'IMMEDIATE',
        ]),

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_MYSQL_URL', env('DB_URL')),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

        'old_sqlite' => [
            'driver' => 'sqlite',
            'database' => env('DB_OLD_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => false,
        ],

        'analytics' => $analyticsConnection,
    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
