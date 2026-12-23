<?php

declare(strict_types=1);

return [
    'db' => [
        // Пример: 'pgsql:host=127.0.0.1;port=5432;dbname=cat_club;charset=utf8'
        'dsn' => 'pgsql:host=127.0.0.1;port=5432;dbname=cat_club',
        'user' => 'postgres',
        'pass' => 'postgres',
    ],
    'site' => [
        'name' => 'КэтКлуб',
    ],
    'admin' => [
        // Секрет подписи JWT. На хостинге задаётся переменной окружения.
        'jwt_secret' => getenv('CATCLUB_JWT_SECRET') ?: 'catclub-admin-dev-secret-change-me',
        'access_ttl' => 900,       // 15 минут
        'refresh_ttl' => 2592000,  // 30 дней
        'cors_origins' => array_values(array_filter(array_map(
            'trim',
            explode(',', getenv('CATCLUB_ADMIN_CORS') ?: 'http://localhost:5173,http://127.0.0.1:5173')
        ))),
    ],
];

