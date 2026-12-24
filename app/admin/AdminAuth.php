<?php

declare(strict_types=1);

/**
 * Аутентификация и авторизация административной панели.
 * Access-токен — JWT (HS256), refresh-токен — случайная строка,
 * в БД хранится только её SHA-256.
 */
final class AdminAuth
{
    public const STAFF_ROLES = ['admin', 'moderator'];

    /** @return array{secret:string,access_ttl:int,refresh_ttl:int,cors_origins:list<string>} */
    public static function settings(array $config): array
    {
        $admin = is_array($config['admin'] ?? null) ? $config['admin'] : [];
        $origins = $admin['cors_origins'] ?? ['http://localhost:5173', 'http://127.0.0.1:5173'];
        if (is_string($origins)) {
            $origins = array_map('trim', explode(',', $origins));
        }
        $origins = array_values(array_filter(
            array_map(static fn($v): string => trim((string)$v), is_array($origins) ? $origins : []),
            static fn(string $v): bool => $v !== ''
        ));

        return [
            'secret' => (string)($admin['jwt_secret'] ?? 'catclub-admin-dev-secret-change-me'),
            'access_ttl' => max(60, (int)($admin['access_ttl'] ?? 900)),
            'refresh_ttl' => max(3600, (int)($admin['refresh_ttl'] ?? 2592000)),
            'cors_origins' => $origins,
        ];
    }

    /** @return array<string,mixed> */
    public static function authenticate(PDO $pdo, array $config): array
    {
        $token = self::bearerToken();
        if ($token === '') {
            throw new AdminException('Требуется авторизация', 401);
        }
        $settings = self::settings($config);
        $claims = AdminJwt::decode($token, $settings['secret']);
        if ($claims === null) {
            throw new AdminException('Токен недействителен или истёк', 401);
        }

        $jti = (string)($claims['jti'] ?? '');
        $userId = (int)($claims['sub'] ?? 0);
        if ($jti === '' || $userId < 1) {
            throw new AdminException('Некорректный токен', 401);
        }
        $st = $pdo->prepare('SELECT 1 FROM admin_revoked_tokens WHERE jti = :jti');
        $st->execute([':jti' => $jti]);
        if ($st->fetchColumn()) {
            throw new AdminException('Токен отозван', 401);
        }

        $user = self::findById($pdo, $userId);
        if (!$user) {
            throw new AdminException('Пользователь не найден', 401);
        }
        if (self::isBanned($user)) {
            throw new AdminException('Учётная запись заблокирована', 401);
        }
        if (!self::isStaff($user)) {
            throw new AdminException('Недостаточно прав для работы в панели', 403);
        }

        return [
            'user' => self::mapUser($user),
            'claims' => $claims,
            'token' => $token,
        ];
    }

    /** @return array{user:array<string,mixed>,claims:array<string,mixed>,token:string} */
    public static function requireStaff(PDO $pdo, array $config): array
    {
        return self::authenticate($pdo, $config);
    }

    /** @return array{user:array<string,mixed>,claims:array<string,mixed>,token:string} */
    public static function requireAdmin(PDO $pdo, array $config): array
    {
        $ctx = self::authenticate($pdo, $config);
        if (($ctx['user']['role'] ?? '') !== 'admin') {
            throw new AdminException('Недостаточно прав для этого действия', 403);
        }

        return $ctx;
    }

    /** @return array<string,mixed> */
    public static function login(PDO $pdo, array $config, string $login, string $password): array
    {
        $login = trim($login);
        if ($login === '' || $password === '') {
            throw new AdminException('Введите логин и пароль', 422);
        }

        $st = $pdo->prepare(
            'SELECT * FROM users
             WHERE LOWER(nick) = LOWER(:login) OR LOWER(contact) = LOWER(:login)
             ORDER BY CASE WHEN LOWER(nick) = LOWER(:login2) THEN 0 ELSE 1 END
             LIMIT 1'
        );
        $st->execute([':login' => $login, ':login2' => $login]);
        $user = $st->fetch();
        if (!$user || !password_verify($password, (string)$user['password_hash'])) {
            throw new AdminException('Неверный логин или пароль', 401);
        }
        if (self::isBanned($user)) {
            throw new AdminException('Учётная запись заблокирована администратором', 403);
        }
        if (!self::isStaff($user)) {
            throw new AdminException('Доступ к панели разрешён только администраторам и модераторам', 403);
        }

        $tokens = self::issueTokens($pdo, $config, $user);

        return [
            'user' => self::mapUser($user),
            'accessToken' => $tokens['accessToken'],
            'refreshToken' => $tokens['refreshToken'],
            'expiresIn' => $tokens['expiresIn'],
        ];
    }

    /** @return array{accessToken:string,refreshToken:string,expiresIn:int,user:array<string,mixed>} */
    public static function refresh(PDO $pdo, array $config, string $refreshToken): array
    {
        if ($refreshToken === '') {
            throw new AdminException('Refresh-токен не передан', 422);
        }
        $hash = hash('sha256', $refreshToken);
        $settings = self::settings($config);

        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                'SELECT rt.id AS token_id, rt.user_id, rt.expires_at, rt.revoked_at, u.*
                 FROM admin_refresh_tokens rt
                 JOIN users u ON u.id = rt.user_id
                 WHERE rt.token_hash = :hash
                 FOR UPDATE'
            );
            $st->execute([':hash' => $hash]);
            $row = $st->fetch();
            if (!$row) {
                throw new AdminException('Refresh-токен не найден', 401);
            }
            if ($row['revoked_at'] !== null || strtotime((string)$row['expires_at']) <= time()) {
                throw new AdminException('Refresh-токен истёк или отозван', 401);
            }
            if (self::isBanned($row)) {
                throw new AdminException('Учётная запись заблокирована', 401);
            }
            if (!self::isStaff($row)) {
                throw new AdminException('Недостаточно прав для работы в панели', 403);
            }

            $revoke = $pdo->prepare('UPDATE admin_refresh_tokens SET revoked_at = NOW() WHERE id = :id');
            $revoke->execute([':id' => (int)$row['token_id']]);

            $tokens = self::issueTokens($pdo, $config, $row);
            $pdo->commit();

            return [
                'accessToken' => $tokens['accessToken'],
                'refreshToken' => $tokens['refreshToken'],
                'expiresIn' => $tokens['expiresIn'],
                'user' => self::mapUser($row),
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array{claims:array<string,mixed>} $context */
    public static function logout(PDO $pdo, array $config, array $context, string $refreshToken = ''): void
    {
        $claims = $context['claims'];
        $jti = (string)($claims['jti'] ?? '');
        $exp = (int)($claims['exp'] ?? (time() + 3600));
        if ($jti !== '') {
            $st = $pdo->prepare(
                'INSERT INTO admin_revoked_tokens (jti, expires_at)
                 VALUES (:jti, to_timestamp(:exp))
                 ON CONFLICT (jti) DO NOTHING'
            );
            $st->execute([':jti' => $jti, ':exp' => $exp]);
        }

        // Выход из панели завершает все refresh-сессии пользователя.
        $st = $pdo->prepare(
            'UPDATE admin_refresh_tokens
             SET revoked_at = NOW()
             WHERE user_id = :uid AND revoked_at IS NULL'
        );
        $st->execute([':uid' => (int)($context['user']['id'] ?? 0)]);

        if ($refreshToken !== '') {
            $hash = hash('sha256', $refreshToken);
            $st = $pdo->prepare(
                'UPDATE admin_refresh_tokens SET revoked_at = NOW()
                 WHERE token_hash = :hash AND revoked_at IS NULL'
            );
            $st->execute([':hash' => $hash]);
        }

        // Чистим старые записи, чтобы таблицы не росли бесконечно.
        $pdo->prepare('DELETE FROM admin_revoked_tokens WHERE expires_at < NOW()')->execute();
        $pdo->prepare('DELETE FROM admin_refresh_tokens WHERE expires_at < NOW()')->execute();
    }

    /** @return array{accessToken:string,refreshToken:string,expiresIn:int} */
    private static function issueTokens(PDO $pdo, array $config, array $user): array
    {
        $settings = self::settings($config);
        $now = time();
        $accessTtl = $settings['access_ttl'];
        $jti = bin2hex(random_bytes(16));
        $accessToken = AdminJwt::encode([
            'sub' => (int)$user['id'],
            'role' => (string)$user['role'],
            'name' => (string)$user['nick'],
            'iat' => $now,
            'exp' => $now + $accessTtl,
            'jti' => $jti,
        ], $settings['secret']);

        $refreshToken = bin2hex(random_bytes(32));
        $st = $pdo->prepare(
            'INSERT INTO admin_refresh_tokens (user_id, token_hash, expires_at)
             VALUES (:uid, :hash, to_timestamp(:exp))'
        );
        $st->execute([
            ':uid' => (int)$user['id'],
            ':hash' => hash('sha256', $refreshToken),
            ':exp' => $now + $settings['refresh_ttl'],
        ]);

        return [
            'accessToken' => $accessToken,
            'refreshToken' => $refreshToken,
            'expiresIn' => $accessTtl,
        ];
    }

    public static function mapUser(array $row): array
    {
        $banned = self::isBanned($row);

        return [
            'id' => (int)($row['id'] ?? 0),
            'nickname' => (string)($row['nick'] ?? ''),
            'email' => (string)($row['contact'] ?? ''),
            'role' => (string)($row['role'] ?? 'user'),
            'status' => $banned ? 'banned' : 'active',
            'createdAt' => (string)($row['created_at'] ?? ''),
            'ban' => $banned ? [
                'reason' => (string)($row['ban_reason'] ?? ''),
                'createdAt' => (string)($row['banned_at'] ?? ''),
                'expiresAt' => $row['banned_until'] !== null ? (string)$row['banned_until'] : null,
            ] : null,
        ];
    }

    public static function isBanned(array $row): bool
    {
        if (empty($row['is_banned'])) {
            return false;
        }
        $until = $row['banned_until'] ?? null;
        if ($until === null || $until === '') {
            return true;
        }
        return strtotime((string)$until) > time();
    }

    public static function isStaff(array $row): bool
    {
        return in_array((string)($row['role'] ?? 'user'), self::STAFF_ROLES, true);
    }

    public static function findById(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM users WHERE id = :id');
        $st->execute([':id' => $id]);
        $row = $st->fetch();

        return $row ?: null;
    }

    public static function bearerToken(): string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!is_string($header) || $header === '') {
            if (function_exists('getallheaders')) {
                foreach (getallheaders() as $name => $value) {
                    if (strtolower((string)$name) === 'authorization') {
                        $header = (string)$value;
                        break;
                    }
                }
            }
        }
        if (!preg_match('/^\s*Bearer\s+(.+?)\s*$/i', (string)$header, $m)) {
            return '';
        }

        return $m[1];
    }
}
