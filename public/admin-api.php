<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/admin/AdminException.php';
require_once __DIR__ . '/../app/admin/AdminResponse.php';
require_once __DIR__ . '/../app/admin/AdminJwt.php';
require_once __DIR__ . '/../app/admin/AdminAuth.php';
require_once __DIR__ . '/../app/admin/AdminRouter.php';
require_once __DIR__ . '/../app/admin/AdminService.php';

$adminSettings = AdminAuth::settings($config);
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$originAllowed = $origin !== '' && in_array($origin, $adminSettings['cors_origins'], true);
if ($originAllowed) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Max-Age: 86400');
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'OPTIONS') {
    http_response_code($originAllowed ? 204 : 403);
    exit;
}

try {
    $pdo = Db::pdo($config);
} catch (Throwable $e) {
    error_log('Admin API DB error: ' . $e->getMessage());
    AdminResponse::error('Сервис временно недоступен', 503);
}

$adminPath = substr((string)$path, strlen('/api/admin'));
if ($adminPath === '' || $adminPath === false) {
    $adminPath = '/';
}

$adminInput = static function (): array {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return is_array($_POST) ? $_POST : [];
};

$staff = static function (callable $handler) use ($pdo, $config): callable {
    return static function (array $params) use ($pdo, $config, $handler): void {
        $ctx = AdminAuth::requireStaff($pdo, $config);
        $handler($ctx, $params);
    };
};

$admin = static function (callable $handler) use ($pdo, $config): callable {
    return static function (array $params) use ($pdo, $config, $handler): void {
        $ctx = AdminAuth::requireAdmin($pdo, $config);
        $handler($ctx, $params);
    };
};

$router = new AdminRouter();

$router->add('GET', '/health', static function (): void {
    AdminResponse::json(['ok' => true, 'service' => 'catclub-admin-api']);
});

$router->add('POST', '/auth/login', static function () use ($pdo, $config, $adminInput): void {
    $input = $adminInput();
    $result = AdminAuth::login(
        $pdo,
        $config,
        (string)($input['login'] ?? ''),
        (string)($input['password'] ?? '')
    );
    AdminResponse::json($result);
});

$router->add('POST', '/auth/refresh', static function () use ($pdo, $config, $adminInput): void {
    $input = $adminInput();
    $result = AdminAuth::refresh($pdo, $config, (string)($input['refreshToken'] ?? ''));
    AdminResponse::json($result);
});

$router->add('POST', '/auth/logout', $staff(static function (array $ctx) use ($pdo, $config, $adminInput): void {
    $input = $adminInput();
    AdminAuth::logout($pdo, $config, $ctx, (string)($input['refreshToken'] ?? ''));
    AdminResponse::json(['ok' => true]);
}));

$router->add('GET', '/auth/me', $staff(static function (array $ctx): void {
    AdminResponse::json($ctx['user']);
}));

$router->add('GET', '/stats', $staff(static function () use ($pdo): void {
    AdminResponse::json(AdminService::stats($pdo));
}));

/* Посты */
$router->add('GET', '/posts', $staff(static function () use ($pdo): void {
    AdminResponse::json(AdminService::posts($pdo, $_GET));
}));

$router->add('POST', '/posts', $staff(static function (array $ctx) use ($pdo, $adminInput): void {
    AdminResponse::json(AdminService::createPost($pdo, $adminInput(), (int)$ctx['user']['id']), 201);
}));

$router->add('GET', '/posts/{id}', $staff(static function (array $ctx, array $params) use ($pdo): void {
    AdminResponse::json(AdminService::post($pdo, (int)$params['id']));
}));

$router->add('PATCH', '/posts/{id}', $staff(static function (array $ctx, array $params) use ($pdo, $adminInput): void {
    AdminResponse::json(AdminService::updatePost($pdo, (int)$params['id'], $adminInput()));
}));

$router->add('DELETE', '/posts/{id}', $staff(static function (array $ctx, array $params) use ($pdo): void {
    AdminService::deletePost($pdo, (int)$params['id']);
    AdminResponse::json(['ok' => true]);
}));

$router->add('POST', '/posts/{id}/remove', $staff(static function (array $ctx, array $params) use ($pdo, $adminInput): void {
    $input = $adminInput();
    AdminResponse::json(AdminService::removePost(
        $pdo,
        (int)$params['id'],
        (string)($input['reason'] ?? 'Нарушение правил'),
        (int)$ctx['user']['id']
    ));
}));

$router->add('POST', '/posts/{id}/restore', $staff(static function (array $ctx, array $params) use ($pdo): void {
    AdminResponse::json(AdminService::restorePost($pdo, (int)$params['id']));
}));

$router->add('POST', '/uploads', $staff(static function () use ($pdo): void {
    $upload = handleImageUpload('file');
    if ($upload['error'] !== '') {
        throw new AdminException($upload['error'], 422);
    }
    if ($upload['url'] === '') {
        throw new AdminException('Файл не выбран', 422);
    }
    AdminResponse::json(['url' => $upload['url']], 201);
}));

/* Темы */
$router->add('GET', '/topics', $staff(static function () use ($pdo): void {
    AdminResponse::json(AdminService::topics($pdo, $_GET));
}));

$router->add('POST', '/topics', $staff(static function () use ($pdo, $adminInput): void {
    AdminResponse::json(AdminService::createTopic($pdo, $adminInput()), 201);
}));

$router->add('GET', '/topics/{id}', $staff(static function (array $ctx, array $params) use ($pdo): void {
    AdminResponse::json(AdminService::topic($pdo, (int)$params['id']));
}));

$router->add('PATCH', '/topics/{id}', $staff(static function (array $ctx, array $params) use ($pdo, $adminInput): void {
    AdminResponse::json(AdminService::updateTopic($pdo, (int)$params['id'], $adminInput()));
}));

$router->add('DELETE', '/topics/{id}', $staff(static function (array $ctx, array $params) use ($pdo): void {
    AdminService::deleteTopic($pdo, (int)$params['id']);
    AdminResponse::json(['ok' => true]);
}));

/* События */
$router->add('GET', '/events', $staff(static function () use ($pdo): void {
    AdminResponse::json(AdminService::events($pdo, $_GET));
}));

$router->add('POST', '/events', $staff(static function () use ($pdo, $adminInput): void {
    AdminResponse::json(AdminService::createEvent($pdo, $adminInput()), 201);
}));

$router->add('GET', '/events/{id}', $staff(static function (array $ctx, array $params) use ($pdo): void {
    AdminResponse::json(AdminService::event($pdo, (int)$params['id']));
}));

$router->add('PATCH', '/events/{id}', $staff(static function (array $ctx, array $params) use ($pdo, $adminInput): void {
    AdminResponse::json(AdminService::updateEvent($pdo, (int)$params['id'], $adminInput()));
}));

$router->add('DELETE', '/events/{id}', $staff(static function (array $ctx, array $params) use ($pdo): void {
    AdminService::deleteEvent($pdo, (int)$params['id']);
    AdminResponse::json(['ok' => true]);
}));

/* Пользователи — только администратор */
$router->add('GET', '/users', $admin(static function () use ($pdo): void {
    AdminResponse::json(AdminService::users($pdo, $_GET));
}));

$router->add('POST', '/users', $admin(static function () use ($pdo, $adminInput): void {
    AdminResponse::json(AdminService::createUser($pdo, $adminInput()), 201);
}));

$router->add('GET', '/users/{id}', $admin(static function (array $ctx, array $params) use ($pdo): void {
    AdminResponse::json(AdminService::user($pdo, (int)$params['id']));
}));

$router->add('PATCH', '/users/{id}/role', $admin(static function (array $ctx, array $params) use ($pdo, $adminInput): void {
    $input = $adminInput();
    AdminResponse::json(AdminService::changeRole(
        $pdo,
        (int)$params['id'],
        (string)($input['role'] ?? ''),
        (int)$ctx['user']['id']
    ));
}));

$router->add('POST', '/users/{id}/ban', $admin(static function (array $ctx, array $params) use ($pdo, $adminInput): void {
    $input = $adminInput();
    AdminResponse::json(AdminService::banUser(
        $pdo,
        (int)$params['id'],
        (string)($input['reason'] ?? ''),
        (int)($input['durationHours'] ?? 0),
        (int)$ctx['user']['id']
    ));
}));

$router->add('DELETE', '/users/{id}/ban', $admin(static function (array $ctx, array $params) use ($pdo): void {
    AdminResponse::json(AdminService::unbanUser($pdo, (int)$params['id']));
}));

$router->add('DELETE', '/users/{id}', $admin(static function (array $ctx, array $params) use ($pdo): void {
    AdminService::deleteUser($pdo, (int)$params['id'], (int)$ctx['user']['id']);
    AdminResponse::json(['ok' => true]);
}));

try {
    $router->dispatch((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $adminPath);
} catch (AdminException $e) {
    AdminResponse::error($e->getMessage(), $e->status(), $e->details());
} catch (Throwable $e) {
    error_log('Admin API error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    AdminResponse::error('Внутренняя ошибка сервера', 500);
}
