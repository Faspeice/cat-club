<?php

declare(strict_types=1);

$dsn = getenv('CATCLUB_DB_DSN') ?: 'pgsql:host=db;port=5432;dbname=cat_club';
$user = getenv('CATCLUB_DB_USER') ?: 'postgres';
$pass = getenv('CATCLUB_DB_PASS') ?: 'postgres';
$cors = getenv('CATCLUB_ADMIN_CORS') ?: 'http://localhost:5173,http://127.0.0.1:5173';

return [
    'db' => [
        'dsn' => $dsn,
        'user' => $user,
        'pass' => $pass,
    ],
    'site' => [
        'name' => 'КэтКлуб',
    ],
    'admin' => [
        'jwt_secret' => getenv('CATCLUB_JWT_SECRET') ?: 'catclub-admin-dev-secret-change-me',
        'access_ttl' => 900,
        'refresh_ttl' => 2592000,
        'cors_origins' => array_values(array_filter(array_map('trim', explode(',', $cors)))),
    ],
];

