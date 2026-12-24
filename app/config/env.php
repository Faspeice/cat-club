<?php

declare(strict_types=1);

/**
 * Конфигурация КэтКлуба из переменных окружения.
 *
 * Поддерживаются:
 *  - CATCLUB_DB_DSN / CATCLUB_DB_USER / CATCLUB_DB_PASS;
 *  - DATABASE_URL (Railway/Heroku-совместимая строка postgresql://...);
 *  - PGHOST / PGPORT / PGDATABASE / PGUSER / PGPASSWORD.
 */
return (static function (): array {
    $env = static function (string $name): ?string {
        $value = getenv($name);
        return $value === false || $value === '' ? null : $value;
    };

    $dsn = $env('CATCLUB_DB_DSN');
    $user = $env('CATCLUB_DB_USER');
    $pass = $env('CATCLUB_DB_PASS');

    $databaseUrl = $env('DATABASE_URL');
    if ($dsn === null && $databaseUrl !== null) {
        $parts = parse_url($databaseUrl);
        if (is_array($parts) && isset($parts['host'])) {
            $database = ltrim((string)($parts['path'] ?? ''), '/');
            if ($database === '') {
                $database = 'railway';
            }
            $dsn = 'pgsql:host=' . $parts['host']
                . ';port=' . (int)($parts['port'] ?? 5432)
                . ';dbname=' . $database;
            if ($user === null && isset($parts['user'])) {
                $user = rawurldecode((string)$parts['user']);
            }
            if ($pass === null && isset($parts['pass'])) {
                $pass = rawurldecode((string)$parts['pass']);
            }
        }
    }

    if ($dsn === null) {
        $host = $env('PGHOST');
        $database = $env('PGDATABASE');
        if ($host !== null && $database !== null) {
            $dsn = 'pgsql:host=' . $host
                . ';port=' . (int)($env('PGPORT') ?? 5432)
                . ';dbname=' . $database;
            $user = $user ?? $env('PGUSER');
            $pass = $pass ?? $env('PGPASSWORD');
        }
    }

    $cors = $env('CATCLUB_ADMIN_CORS')
        ?? 'http://localhost:5173,http://127.0.0.1:5173';

    return [
        'db' => [
            'dsn' => $dsn ?? 'pgsql:host=127.0.0.1;port=5432;dbname=cat_club',
            'user' => $user ?? 'postgres',
            'pass' => $pass ?? 'postgres',
        ],
        'site' => [
            'name' => 'КэтКлуб',
        ],
        'admin' => [
            'jwt_secret' => $env('CATCLUB_JWT_SECRET')
                ?? 'catclub-admin-dev-secret-change-me',
            'access_ttl' => 900,
            'refresh_ttl' => 2592000,
            'cors_origins' => array_values(array_filter(array_map(
                'trim',
                explode(',', $cors)
            ))),
        ],
    ];
})();
