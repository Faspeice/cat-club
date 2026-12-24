<?php

declare(strict_types=1);

/**
 * Прикладные операции административной панели: посты, темы, события,
 * пользователи и статистика. Все запросы параметризованы.
 */
final class AdminService
{
    /* ------------------------------------------------------------------ */
    /* Посты                                                              */
    /* ------------------------------------------------------------------ */

    /** @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int} */
    public static function posts(PDO $pdo, array $query): array
    {
        $page = max(1, (int)($query['page'] ?? 1));
        $perPage = min(50, max(1, (int)($query['perPage'] ?? 20)));
        $where = ['1 = 1'];
        $params = [];

        $status = (string)($query['status'] ?? 'all');
        if ($status === 'published') {
            $where[] = 'p.removed_at IS NULL';
        } elseif ($status === 'removed') {
            $where[] = 'p.removed_at IS NOT NULL';
        }

        $q = trim((string)($query['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(p.title ILIKE :q OR p.body ILIKE :q OR u.nick ILIKE :q)';
            $params[':q'] = '%' . self::escapeLike($q) . '%';
        }

        $topicId = (int)($query['topicId'] ?? 0);
        if ($topicId > 0) {
            $where[] = 'p.topic_id = :topic';
            $params[':topic'] = $topicId;
        }

        $whereSql = implode(' AND ', $where);
        $countSt = $pdo->prepare(
            'SELECT COUNT(*) FROM posts p JOIN users u ON u.id = p.user_id WHERE ' . $whereSql
        );
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $order = self::postOrder((string)($query['sort'] ?? 'created_at_desc'));
        $sql = 'SELECT p.*, u.nick AS author_nick, COALESCE(t.title, \'\') AS topic_title,
                       (SELECT COUNT(*) FROM post_views pv WHERE pv.post_id = p.id)::int AS views
                FROM posts p
                JOIN users u ON u.id = p.user_id
                LEFT JOIN topics t ON t.id = p.topic_id
                WHERE ' . $whereSql . '
                ORDER BY ' . $order . '
                LIMIT :limit OFFSET :offset';
        $st = $pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $st->bindValue($key, $value);
        }
        $st->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $st->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $st->execute();

        $items = array_map(static fn(array $row): array => self::mapPost($row), $st->fetchAll());

        return ['items' => $items, 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }

    /** @return array<string,mixed> */
    public static function post(PDO $pdo, int $id): array
    {
        $st = $pdo->prepare(
            'SELECT p.*, u.nick AS author_nick, COALESCE(t.title, \'\') AS topic_title,
                    (SELECT COUNT(*) FROM post_views pv WHERE pv.post_id = p.id)::int AS views
             FROM posts p
             JOIN users u ON u.id = p.user_id
             LEFT JOIN topics t ON t.id = p.topic_id
             WHERE p.id = :id'
        );
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        if (!$row) {
            throw new AdminException('Пост не найден', 404);
        }

        return self::mapPost($row);
    }

    /** @return array<string,mixed> */
    public static function createPost(PDO $pdo, array $data, int $authorId): array
    {
        $title = self::requiredText($data, 'title', 'Заголовок', 3, 200);
        $body = self::requiredText($data, 'body', 'Текст поста', 1, 8000);
        $topicId = self::nullableId($data['topicId'] ?? null);
        if ($topicId !== null) {
            self::assertTopicExists($pdo, $topicId);
        }
        $photoUrl = self::photoUrl($data['photoUrl'] ?? '');
        $views = 0;

        $st = $pdo->prepare(
            'INSERT INTO posts (user_id, topic_id, title, body, photo_url)
             VALUES (:uid, :tid, :title, :body, :photo) RETURNING id'
        );
        $st->execute([
            ':uid' => $authorId,
            ':tid' => $topicId,
            ':title' => $title,
            ':body' => $body,
            ':photo' => $photoUrl,
        ]);
        $id = (int)$st->fetchColumn();

        return self::post($pdo, $id);
    }

    /** @return array<string,mixed> */
    public static function updatePost(PDO $pdo, int $id, array $data): array
    {
        $current = self::post($pdo, $id);
        $title = array_key_exists('title', $data)
            ? self::requiredText($data, 'title', 'Заголовок', 3, 200)
            : $current['title'];
        $body = array_key_exists('body', $data)
            ? self::requiredText($data, 'body', 'Текст поста', 1, 8000)
            : $current['body'];
        if (array_key_exists('topicId', $data)) {
            $topicId = self::nullableId($data['topicId']);
            if ($topicId !== null) {
                self::assertTopicExists($pdo, $topicId);
            }
        } else {
            $topicId = $current['topicId'];
        }
        $photoUrl = array_key_exists('photoUrl', $data)
            ? self::photoUrl($data['photoUrl'])
            : $current['photoUrl'];

        $st = $pdo->prepare(
            'UPDATE posts
             SET title = :title, body = :body, topic_id = :tid, photo_url = :photo, updated_at = NOW()
             WHERE id = :id'
        );
        $st->execute([
            ':title' => $title,
            ':body' => $body,
            ':tid' => $topicId,
            ':photo' => $photoUrl,
            ':id' => $id,
        ]);

        return self::post($pdo, $id);
    }

    /** @return array<string,mixed> */
    public static function removePost(PDO $pdo, int $id, string $reason, int $actorId): array
    {
        self::post($pdo, $id);
        $reason = trim($reason);
        if (mb_strlen($reason) > 500) {
            $reason = mb_substr($reason, 0, 500);
        }
        $st = $pdo->prepare(
            'UPDATE posts
             SET removed_at = NOW(), removed_reason = :reason, removed_by = :by, updated_at = NOW()
             WHERE id = :id'
        );
        $st->execute([':reason' => $reason !== '' ? $reason : 'Нарушение правил', ':by' => $actorId, ':id' => $id]);

        return self::post($pdo, $id);
    }

    /** @return array<string,mixed> */
    public static function restorePost(PDO $pdo, int $id): array
    {
        self::post($pdo, $id);
        $st = $pdo->prepare(
            'UPDATE posts
             SET removed_at = NULL, removed_reason = NULL, removed_by = NULL, updated_at = NOW()
             WHERE id = :id'
        );
        $st->execute([':id' => $id]);

        return self::post($pdo, $id);
    }

    public static function deletePost(PDO $pdo, int $id): void
    {
        self::post($pdo, $id);
        $st = $pdo->prepare('DELETE FROM posts WHERE id = :id');
        $st->execute([':id' => $id]);
    }

    /* ------------------------------------------------------------------ */
    /* Темы                                                               */
    /* ------------------------------------------------------------------ */

    /** @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int} */
    public static function topics(PDO $pdo, array $query): array
    {
        $page = max(1, (int)($query['page'] ?? 1));
        $perPage = min(50, max(1, (int)($query['perPage'] ?? 20)));
        $where = ['1 = 1'];
        $params = [];
        $q = trim((string)($query['q'] ?? ''));
        if ($q !== '') {
            $where[] = 't.title ILIKE :q';
            $params[':q'] = '%' . self::escapeLike($q) . '%';
        }
        $whereSql = implode(' AND ', $where);

        $countSt = $pdo->prepare('SELECT COUNT(*) FROM topics t WHERE ' . $whereSql);
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $orders = [
            'posts_desc' => 'posts_count DESC, t.title ASC',
            'title_desc' => 't.title DESC',
            'created_desc' => 't.created_at DESC',
            'title_asc' => 't.title ASC',
        ];
        $order = $orders[(string)($query['sort'] ?? 'title_asc')] ?? $orders['title_asc'];

        $st = $pdo->prepare(
            'SELECT t.*, (SELECT COUNT(*) FROM posts p WHERE p.topic_id = t.id)::int AS posts_count
             FROM topics t WHERE ' . $whereSql . '
             ORDER BY ' . $order . ' LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $key => $value) {
            $st->bindValue($key, $value);
        }
        $st->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $st->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $st->execute();
        $items = array_map(static fn(array $row): array => self::mapTopic($row), $st->fetchAll());

        return ['items' => $items, 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }

    /** @return array<string,mixed> */
    public static function topic(PDO $pdo, int $id): array
    {
        $st = $pdo->prepare(
            'SELECT t.*, (SELECT COUNT(*) FROM posts p WHERE p.topic_id = t.id)::int AS posts_count
             FROM topics t WHERE t.id = :id'
        );
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        if (!$row) {
            throw new AdminException('Тема не найдена', 404);
        }

        return self::mapTopic($row);
    }

    /** @return array<string,mixed> */
    public static function createTopic(PDO $pdo, array $data): array
    {
        $title = self::requiredText($data, 'title', 'Название темы', 2, 120);
        self::assertTopicUnique($pdo, $title);
        $slug = self::uniqueSlug($pdo, self::slugify($title), 0);

        $st = $pdo->prepare('INSERT INTO topics (title, slug) VALUES (:title, :slug) RETURNING id');
        $st->execute([':title' => $title, ':slug' => $slug]);

        return self::topic($pdo, (int)$st->fetchColumn());
    }

    /** @return array<string,mixed> */
    public static function updateTopic(PDO $pdo, int $id, array $data): array
    {
        $current = self::topic($pdo, $id);
        $title = array_key_exists('title', $data)
            ? self::requiredText($data, 'title', 'Название темы', 2, 120)
            : $current['title'];
        self::assertTopicUnique($pdo, $title, $id);

        $slug = $current['slug'];
        if (array_key_exists('slug', $data) && trim((string)$data['slug']) !== '') {
            $slug = self::normalizeSlug((string)$data['slug']);
            self::assertSlugUnique($pdo, $slug, $id);
        }

        $st = $pdo->prepare(
            'UPDATE topics SET title = :title, slug = :slug, updated_at = NOW() WHERE id = :id'
        );
        $st->execute([':title' => $title, ':slug' => $slug, ':id' => $id]);

        return self::topic($pdo, $id);
    }

    public static function deleteTopic(PDO $pdo, int $id): void
    {
        $topic = self::topic($pdo, $id);
        if ((int)$topic['postsCount'] > 0) {
            throw new AdminException(
                'Нельзя удалить тему: к ней привязано постов — ' . $topic['postsCount'],
                409,
                ['postsCount' => $topic['postsCount']]
            );
        }
        $st = $pdo->prepare('DELETE FROM topics WHERE id = :id');
        $st->execute([':id' => $id]);
    }

    /* ------------------------------------------------------------------ */
    /* События                                                            */
    /* ------------------------------------------------------------------ */

    /** @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int} */
    public static function events(PDO $pdo, array $query): array
    {
        $page = max(1, (int)($query['page'] ?? 1));
        $perPage = min(50, max(1, (int)($query['perPage'] ?? 20)));
        $where = ['1 = 1'];
        $params = [];

        $scope = (string)($query['scope'] ?? 'all');
        if ($scope === 'upcoming') {
            $where[] = 'e.starts_at >= NOW()';
        } elseif ($scope === 'past') {
            $where[] = 'e.starts_at < NOW()';
        }
        $q = trim((string)($query['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(e.title ILIKE :q OR e.place ILIKE :q OR e.body ILIKE :q)';
            $params[':q'] = '%' . self::escapeLike($q) . '%';
        }
        $whereSql = implode(' AND ', $where);

        $countSt = $pdo->prepare('SELECT COUNT(*) FROM events e WHERE ' . $whereSql);
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $orders = [
            'starts_at_desc' => 'e.starts_at DESC, e.id DESC',
            'title_asc' => 'e.title ASC',
            'title_desc' => 'e.title DESC',
            'created_at_desc' => 'e.created_at DESC',
            'starts_at_asc' => 'e.starts_at ASC, e.id ASC',
        ];
        $order = $orders[(string)($query['sort'] ?? 'starts_at_asc')] ?? $orders['starts_at_asc'];

        $st = $pdo->prepare(
            'SELECT e.* FROM events e WHERE ' . $whereSql . '
             ORDER BY ' . $order . ' LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $key => $value) {
            $st->bindValue($key, $value);
        }
        $st->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $st->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $st->execute();
        $items = array_map(static fn(array $row): array => self::mapEvent($row), $st->fetchAll());

        return ['items' => $items, 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }

    /** @return array<string,mixed> */
    public static function event(PDO $pdo, int $id): array
    {
        $st = $pdo->prepare('SELECT * FROM events WHERE id = :id');
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        if (!$row) {
            throw new AdminException('Событие не найдено', 404);
        }

        return self::mapEvent($row);
    }

    /** @return array<string,mixed> */
    public static function createEvent(PDO $pdo, array $data): array
    {
        $title = self::requiredText($data, 'title', 'Название события', 3, 140);
        $body = self::optionalText($data['body'] ?? '', 5000);
        $place = self::optionalText($data['place'] ?? '', 200);
        $startsAt = self::requiredDate($data['startsAt'] ?? '', 'Дата и время начала');
        $endsAt = self::optionalDate($data['endsAt'] ?? '', 'Дата и время окончания');
        self::assertEndAfterStart($startsAt, $endsAt);

        $st = $pdo->prepare(
            'INSERT INTO events (title, body, place, starts_at, ends_at)
             VALUES (:title, :body, :place, :starts, :ends) RETURNING id'
        );
        $st->execute([
            ':title' => $title,
            ':body' => $body,
            ':place' => $place,
            ':starts' => $startsAt,
            ':ends' => $endsAt,
        ]);

        return self::event($pdo, (int)$st->fetchColumn());
    }

    /** @return array<string,mixed> */
    public static function updateEvent(PDO $pdo, int $id, array $data): array
    {
        $current = self::event($pdo, $id);
        $title = array_key_exists('title', $data)
            ? self::requiredText($data, 'title', 'Название события', 3, 140)
            : $current['title'];
        $body = array_key_exists('body', $data)
            ? self::optionalText($data['body'], 5000)
            : $current['body'];
        $place = array_key_exists('place', $data)
            ? self::optionalText($data['place'], 200)
            : $current['place'];
        $startsAt = array_key_exists('startsAt', $data)
            ? self::requiredDate($data['startsAt'], 'Дата и время начала')
            : self::requiredDate($current['startsAt'], 'Дата и время начала');
        $endsAt = array_key_exists('endsAt', $data)
            ? self::optionalDate($data['endsAt'], 'Дата и время окончания')
            : self::optionalDate($current['endsAt'] ?? '', 'Дата и время окончания');
        self::assertEndAfterStart($startsAt, $endsAt);

        $st = $pdo->prepare(
            'UPDATE events
             SET title = :title, body = :body, place = :place,
                 starts_at = :starts, ends_at = :ends, updated_at = NOW()
             WHERE id = :id'
        );
        $st->execute([
            ':title' => $title,
            ':body' => $body,
            ':place' => $place,
            ':starts' => $startsAt,
            ':ends' => $endsAt,
            ':id' => $id,
        ]);

        return self::event($pdo, $id);
    }

    public static function deleteEvent(PDO $pdo, int $id): void
    {
        self::event($pdo, $id);
        $st = $pdo->prepare('DELETE FROM events WHERE id = :id');
        $st->execute([':id' => $id]);
    }

    /* ------------------------------------------------------------------ */
    /* Пользователи                                                        */
    /* ------------------------------------------------------------------ */

    /** @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int} */
    public static function users(PDO $pdo, array $query): array
    {
        $page = max(1, (int)($query['page'] ?? 1));
        $perPage = min(50, max(1, (int)($query['perPage'] ?? 20)));
        $where = ['1 = 1'];
        $params = [];

        $role = (string)($query['role'] ?? '');
        if (in_array($role, ['user', 'moderator', 'admin'], true)) {
            $where[] = 'u.role = :role';
            $params[':role'] = $role;
        }

        $status = (string)($query['status'] ?? 'all');
        $banSql = '(u.is_banned AND (u.banned_until IS NULL OR u.banned_until > NOW()))';
        if ($status === 'banned') {
            $where[] = $banSql;
        } elseif ($status === 'active') {
            $where[] = 'NOT ' . $banSql;
        }

        $q = trim((string)($query['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(u.nick ILIKE :q OR u.contact ILIKE :q)';
            $params[':q'] = '%' . self::escapeLike($q) . '%';
        }
        $whereSql = implode(' AND ', $where);

        $countSt = $pdo->prepare('SELECT COUNT(*) FROM users u WHERE ' . $whereSql);
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $orders = [
            'created_at_desc' => 'u.created_at DESC, u.id DESC',
            'created_at_asc' => 'u.created_at ASC, u.id ASC',
            'nick_asc' => 'u.nick ASC',
            'nick_desc' => 'u.nick DESC',
            'posts_desc' => 'posts_count DESC, u.nick ASC',
        ];
        $order = $orders[(string)($query['sort'] ?? 'created_at_desc')] ?? $orders['created_at_desc'];

        $st = $pdo->prepare(
            'SELECT u.*,
                    (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id)::int AS posts_count,
                    (SELECT COUNT(*) FROM comments c WHERE c.user_id = u.id)::int AS comments_count,
                    (SELECT COUNT(*) FROM pets pet WHERE pet.owner_id = u.id)::int AS pets_count
             FROM users u WHERE ' . $whereSql . '
             ORDER BY ' . $order . ' LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $key => $value) {
            $st->bindValue($key, $value);
        }
        $st->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $st->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $st->execute();
        $items = array_map(static fn(array $row): array => self::mapUserRow($row), $st->fetchAll());

        return ['items' => $items, 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }

    /** @return array<string,mixed> */
    public static function user(PDO $pdo, int $id): array
    {
        $st = $pdo->prepare(
            'SELECT u.*,
                    (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id)::int AS posts_count,
                    (SELECT COUNT(*) FROM comments c WHERE c.user_id = u.id)::int AS comments_count,
                    (SELECT COUNT(*) FROM pets pet WHERE pet.owner_id = u.id)::int AS pets_count
             FROM users u WHERE u.id = :id'
        );
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        if (!$row) {
            throw new AdminException('Пользователь не найден', 404);
        }

        return self::mapUserRow($row);
    }

    /** @return array<string,mixed> */
    public static function createUser(PDO $pdo, array $data): array
    {
        $nick = self::requiredText($data, 'nickname', 'Логин', 3, 30);
        if (!preg_match('/^[\p{L}\p{N}_-]{3,30}$/u', $nick)) {
            throw new AdminException('Логин должен содержать 3–30 букв, цифр, дефис или подчёркивание', 422);
        }
        $contact = self::requiredText($data, 'email', 'Контакт', 3, 120);
        $password = (string)($data['password'] ?? '');
        if (mb_strlen($password) < 8) {
            throw new AdminException('Пароль должен быть не короче 8 символов', 422);
        }
        $role = (string)($data['role'] ?? 'user');
        if (!in_array($role, ['user', 'moderator', 'admin'], true)) {
            throw new AdminException('Недопустимая роль', 422);
        }

        $st = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(nick) = LOWER(:nick)');
        $st->execute([':nick' => $nick]);
        if ($st->fetchColumn()) {
            throw new AdminException('Пользователь с таким логином уже существует', 409);
        }
        $st = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(contact) = LOWER(:contact)');
        $st->execute([':contact' => $contact]);
        if ($st->fetchColumn()) {
            throw new AdminException('Пользователь с таким контактом уже существует', 409);
        }

        $st = $pdo->prepare(
            'INSERT INTO users (nick, contact, password_hash, role)
             VALUES (:nick, :contact, :hash, :role) RETURNING id'
        );
        $st->execute([
            ':nick' => $nick,
            ':contact' => $contact,
            ':hash' => password_hash($password, PASSWORD_DEFAULT),
            ':role' => $role,
        ]);

        return self::user($pdo, (int)$st->fetchColumn());
    }

    /** @return array<string,mixed> */
    public static function changeRole(PDO $pdo, int $id, string $role, int $actorId): array
    {
        if (!in_array($role, ['user', 'moderator', 'admin'], true)) {
            throw new AdminException('Недопустимая роль', 422);
        }
        $user = self::user($pdo, $id);
        if ($id === $actorId && $role !== $user['role']) {
            throw new AdminException('Нельзя изменить собственную роль', 409);
        }
        if ($user['role'] === 'admin' && $role !== 'admin') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND id <> :id");
            $st->execute([':id' => $id]);
            if ((int)$st->fetchColumn() === 0) {
                throw new AdminException('Нельзя снять роль с последнего администратора', 409);
            }
        }

        $st = $pdo->prepare('UPDATE users SET role = :role, updated_at = NOW() WHERE id = :id');
        $st->execute([':role' => $role, ':id' => $id]);

        return self::user($pdo, $id);
    }

    /** @return array<string,mixed> */
    public static function banUser(PDO $pdo, int $id, string $reason, int $durationHours, int $actorId): array
    {
        $user = self::user($pdo, $id);
        if ($id === $actorId) {
            throw new AdminException('Нельзя заблокировать собственную учётную запись', 409);
        }
        if ($user['role'] === 'admin') {
            throw new AdminException('Нельзя заблокировать администратора', 409);
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new AdminException('Укажите причину блокировки (минимум 3 символа)', 422);
        }
        if (mb_strlen($reason) > 500) {
            throw new AdminException('Причина блокировки слишком длинная', 422);
        }
        if ($durationHours < 0 || $durationHours > 8760) {
            throw new AdminException('Срок блокировки должен быть от 0 до 8760 часов', 422);
        }

        $st = $pdo->prepare(
            'UPDATE users
             SET is_banned = TRUE, ban_reason = :reason, banned_at = NOW(),
                 banned_until = CASE WHEN :hours = 0 THEN NULL ELSE NOW() + (:hours * INTERVAL \'1 hour\') END,
                 updated_at = NOW()
             WHERE id = :id'
        );
        $st->execute([':reason' => $reason, ':hours' => $durationHours, ':id' => $id]);

        // Завершаем все административные сессии заблокированного.
        $pdo->prepare(
            'UPDATE admin_refresh_tokens SET revoked_at = NOW() WHERE user_id = :id AND revoked_at IS NULL'
        )->execute([':id' => $id]);

        return self::user($pdo, $id);
    }

    /** @return array<string,mixed> */
    public static function unbanUser(PDO $pdo, int $id): array
    {
        self::user($pdo, $id);
        $st = $pdo->prepare(
            'UPDATE users
             SET is_banned = FALSE, ban_reason = NULL, banned_at = NULL, banned_until = NULL, updated_at = NOW()
             WHERE id = :id'
        );
        $st->execute([':id' => $id]);

        return self::user($pdo, $id);
    }

    public static function deleteUser(PDO $pdo, int $id, int $actorId): void
    {
        $user = self::user($pdo, $id);
        if ($id === $actorId) {
            throw new AdminException('Нельзя удалить собственную учётную запись', 409);
        }
        if ($user['role'] === 'admin') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND id <> :id");
            $st->execute([':id' => $id]);
            if ((int)$st->fetchColumn() === 0) {
                throw new AdminException('Нельзя удалить последнего администратора', 409);
            }
        }
        $st = $pdo->prepare('DELETE FROM users WHERE id = :id');
        $st->execute([':id' => $id]);
    }

    /* ------------------------------------------------------------------ */
    /* Статистика                                                          */
    /* ------------------------------------------------------------------ */

    /** @return array<string,mixed> */
    public static function stats(PDO $pdo): array
    {
        $scalar = static fn(string $sql): int => (int)$pdo->query($sql)->fetchColumn();
        $banSql = '(is_banned AND (banned_until IS NULL OR banned_until > NOW()))';

        $counts = [
            'users' => $scalar('SELECT COUNT(*) FROM users'),
            'staff' => $scalar("SELECT COUNT(*) FROM users WHERE role IN ('admin','moderator')"),
            'admins' => $scalar("SELECT COUNT(*) FROM users WHERE role = 'admin'"),
            'moderators' => $scalar("SELECT COUNT(*) FROM users WHERE role = 'moderator'"),
            'banned' => $scalar('SELECT COUNT(*) FROM users WHERE ' . $banSql),
            'posts' => $scalar('SELECT COUNT(*) FROM posts'),
            'publishedPosts' => $scalar('SELECT COUNT(*) FROM posts WHERE removed_at IS NULL'),
            'removedPosts' => $scalar('SELECT COUNT(*) FROM posts WHERE removed_at IS NOT NULL'),
            'topics' => $scalar('SELECT COUNT(*) FROM topics'),
            'events' => $scalar('SELECT COUNT(*) FROM events'),
            'upcomingEvents' => $scalar('SELECT COUNT(*) FROM events WHERE starts_at >= NOW()'),
            'views' => $scalar('SELECT COUNT(*) FROM post_views'),
        ];

        $postsByMonth = self::monthSeries($pdo, 'posts', 'created_at');
        $eventsByMonth = self::monthSeries($pdo, 'events', 'starts_at');
        $viewsByDay = self::daySeries($pdo, 'post_views', 'viewed_at', 14);

        $topicsSt = $pdo->query(
            'SELECT t.id, t.title, COUNT(p.id)::int AS posts_count
             FROM topics t LEFT JOIN posts p ON p.topic_id = t.id
             GROUP BY t.id, t.title ORDER BY posts_count DESC, t.title ASC LIMIT 8'
        );
        $topTopics = array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'title' => (string)$r['title'],
            'postsCount' => (int)$r['posts_count'],
        ], $topicsSt->fetchAll());

        $topPostsSt = $pdo->query(
            'SELECT p.id, p.title, u.nick AS author_nick, COUNT(pv.id)::int AS views
             FROM posts p
             JOIN users u ON u.id = p.user_id
             LEFT JOIN post_views pv ON pv.post_id = p.id
             WHERE p.removed_at IS NULL
             GROUP BY p.id, p.title, u.nick, p.created_at
             ORDER BY views DESC, p.created_at DESC
             LIMIT 5'
        );
        $topPosts = array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'title' => (string)$r['title'],
            'author' => (string)$r['author_nick'],
            'views' => (int)$r['views'],
        ], $topPostsSt->fetchAll());

        $recentEventsSt = $pdo->query(
            'SELECT * FROM events WHERE starts_at >= NOW() ORDER BY starts_at ASC LIMIT 5'
        );
        $recentEvents = array_map(static fn(array $r): array => self::mapEvent($r), $recentEventsSt->fetchAll());

        $rolesSt = $pdo->query('SELECT role, COUNT(*)::int AS count FROM users GROUP BY role');
        $roles = ['user' => 0, 'moderator' => 0, 'admin' => 0];
        foreach ($rolesSt->fetchAll() as $row) {
            $roles[(string)$row['role']] = (int)$row['count'];
        }

        return [
            'counts' => $counts,
            'postsByMonth' => $postsByMonth,
            'eventsByMonth' => $eventsByMonth,
            'viewsByDay' => $viewsByDay,
            'postsByStatus' => [
                'published' => $counts['publishedPosts'],
                'removed' => $counts['removedPosts'],
            ],
            'roles' => $roles,
            'topTopics' => $topTopics,
            'topPosts' => $topPosts,
            'recentEvents' => $recentEvents,
        ];
    }

    /** @return list<array{month:string,count:int}> */
    private static function monthSeries(PDO $pdo, string $table, string $column): array
    {
        $sql = "SELECT to_char(m.month, 'YYYY-MM') AS month, COALESCE(c.cnt, 0)::int AS count
                FROM generate_series(
                    date_trunc('month', NOW()) - INTERVAL '5 months',
                    date_trunc('month', NOW()),
                    INTERVAL '1 month'
                ) AS m(month)
                LEFT JOIN (
                    SELECT date_trunc('month', {$column}) AS month, COUNT(*) AS cnt
                    FROM {$table}
                    GROUP BY 1
                ) AS c ON c.month = m.month
                ORDER BY m.month";
        $rows = $pdo->query($sql)->fetchAll();

        return array_map(static fn(array $r): array => [
            'month' => (string)$r['month'],
            'count' => (int)$r['count'],
        ], $rows);
    }

    /** @return list<array{day:string,count:int}> */
    private static function daySeries(PDO $pdo, string $table, string $column, int $days): array
    {
        $days = max(1, min(60, $days));
        $sql = "SELECT to_char(d.day, 'YYYY-MM-DD') AS day, COALESCE(c.cnt, 0)::int AS count
                FROM generate_series(
                    CURRENT_DATE - ({$days} - 1),
                    CURRENT_DATE,
                    INTERVAL '1 day'
                ) AS d(day)
                LEFT JOIN (
                    SELECT {$column}::date AS day, COUNT(*) AS cnt
                    FROM {$table}
                    GROUP BY 1
                ) AS c ON c.day = d.day::date
                ORDER BY d.day";
        $rows = $pdo->query($sql)->fetchAll();

        return array_map(static fn(array $r): array => [
            'day' => (string)$r['day'],
            'count' => (int)$r['count'],
        ], $rows);
    }

    /* ------------------------------------------------------------------ */
    /* Преобразование записей и валидация                                 */
    /* ------------------------------------------------------------------ */

    private static function mapPost(array $row): array
    {
        $removed = !empty($row['removed_at']);

        return [
            'id' => (int)$row['id'],
            'userId' => (int)$row['user_id'],
            'topicId' => $row['topic_id'] !== null ? (int)$row['topic_id'] : null,
            'title' => (string)$row['title'],
            'body' => (string)$row['body'],
            'photoUrl' => (string)($row['photo_url'] ?? ''),
            'status' => $removed ? 'removed' : 'published',
            'removedReason' => $row['removed_reason'] ?? null,
            'removedAt' => $row['removed_at'] ?? null,
            'createdAt' => (string)$row['created_at'],
            'updatedAt' => (string)$row['updated_at'],
            'author' => [
                'id' => (int)$row['user_id'],
                'nickname' => (string)($row['author_nick'] ?? $row['nick'] ?? ''),
            ],
            'topic' => (string)($row['topic_title'] ?? ''),
            'reportsCount' => 0,
            'lastReport' => null,
            'views' => (int)($row['views'] ?? 0),
        ];
    }

    private static function mapTopic(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'title' => (string)$row['title'],
            'slug' => (string)$row['slug'],
            'postsCount' => (int)($row['posts_count'] ?? 0),
            'createdAt' => (string)$row['created_at'],
            'updatedAt' => (string)$row['updated_at'],
        ];
    }

    private static function mapEvent(array $row): array
    {
        $start = strtotime((string)$row['starts_at']) ?: 0;
        $end = !empty($row['ends_at']) ? (strtotime((string)$row['ends_at']) ?: 0) : 0;
        $now = time();
        if ($start > $now) {
            $status = 'upcoming';
        } elseif ($end > 0 && $end < $now) {
            $status = 'past';
        } else {
            $status = 'ongoing';
        }

        return [
            'id' => (int)$row['id'],
            'title' => (string)$row['title'],
            'body' => (string)($row['body'] ?? ''),
            'place' => (string)($row['place'] ?? ''),
            'startsAt' => (string)$row['starts_at'],
            'endsAt' => !empty($row['ends_at']) ? (string)$row['ends_at'] : null,
            'status' => $status,
            'createdAt' => (string)$row['created_at'],
            'updatedAt' => (string)$row['updated_at'],
        ];
    }

    private static function mapUserRow(array $row): array
    {
        return array_merge(AdminAuth::mapUser($row), [
            'postsCount' => (int)($row['posts_count'] ?? 0),
            'commentsCount' => (int)($row['comments_count'] ?? 0),
            'petsCount' => (int)($row['pets_count'] ?? 0),
        ]);
    }

    private static function requiredText(array $data, string $key, string $label, int $min, int $max): string
    {
        $value = trim((string)($data[$key] ?? ''));
        if (mb_strlen($value) < $min) {
            throw new AdminException($label . ': минимум ' . $min . ' симв.', 422);
        }
        if (mb_strlen($value) > $max) {
            throw new AdminException($label . ': максимум ' . $max . ' симв.', 422);
        }

        return $value;
    }

    private static function optionalText(mixed $value, int $max): string
    {
        $value = trim((string)$value);
        if (mb_strlen($value) > $max) {
            throw new AdminException('Слишком длинный текст (максимум ' . $max . ' симв.)', 422);
        }

        return $value;
    }

    private static function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $id = (int)$value;
        if ($id < 1) {
            throw new AdminException('Некорректный идентификатор', 422);
        }

        return $id;
    }

    private static function photoUrl(mixed $value): string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return '';
        }
        if (mb_strlen($value) > 500) {
            throw new AdminException('Слишком длинный адрес изображения', 422);
        }
        if (!str_starts_with($value, '/uploads/') && filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw new AdminException('Адрес изображения должен быть http(s)-ссылкой или /uploads/...', 422);
        }

        return $value;
    }

    private static function requiredDate(mixed $value, string $label): string
    {
        $value = trim((string)$value);
        if ($value === '') {
            throw new AdminException($label . ' обязательны', 422);
        }
        try {
            $date = new DateTimeImmutable($value);
        } catch (Throwable) {
            throw new AdminException($label . ': некорректная дата', 422);
        }

        return $date->format('Y-m-d H:i:sP');
    }

    private static function optionalDate(mixed $value, string $label): ?string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }

        return self::requiredDate($value, $label);
    }

    private static function assertEndAfterStart(string $start, ?string $end): void
    {
        if ($end === null) {
            return;
        }
        if ((new DateTimeImmutable($end)) <= (new DateTimeImmutable($start))) {
            throw new AdminException('Окончание события должно быть позже начала', 422);
        }
    }

    private static function assertTopicExists(PDO $pdo, int $id): void
    {
        $st = $pdo->prepare('SELECT 1 FROM topics WHERE id = :id');
        $st->execute([':id' => $id]);
        if (!$st->fetchColumn()) {
            throw new AdminException('Тема не найдена', 422);
        }
    }

    private static function assertTopicUnique(PDO $pdo, string $title, int $exceptId = 0): void
    {
        $st = $pdo->prepare('SELECT 1 FROM topics WHERE LOWER(title) = LOWER(:title) AND id <> :id');
        $st->execute([':title' => $title, ':id' => $exceptId]);
        if ($st->fetchColumn()) {
            throw new AdminException('Тема с таким названием уже существует', 409);
        }
    }

    private static function assertSlugUnique(PDO $pdo, string $slug, int $exceptId): void
    {
        $st = $pdo->prepare('SELECT 1 FROM topics WHERE slug = :slug AND id <> :id');
        $st->execute([':slug' => $slug, ':id' => $exceptId]);
        if ($st->fetchColumn()) {
            throw new AdminException('Тема с таким адресом (slug) уже существует', 409);
        }
    }

    private static function uniqueSlug(PDO $pdo, string $base, int $exceptId): string
    {
        $base = $base !== '' ? $base : 'topic';
        $slug = $base;
        $i = 2;
        while (true) {
            $st = $pdo->prepare('SELECT 1 FROM topics WHERE slug = :slug AND id <> :id');
            $st->execute([':slug' => $slug, ':id' => $exceptId]);
            if (!$st->fetchColumn()) {
                return $slug;
            }
            $slug = $base . '-' . $i++;
        }
    }

    private static function slugify(string $text): string
    {
        $map = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
            'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
            'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '',
            'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        ];
        $text = mb_strtolower($text);
        $text = strtr($text, $map);
        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';

        return trim($text, '-');
    }

    private static function normalizeSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9-]+/', '-', $slug) ?? '';

        return trim($slug, '-');
    }

    private static function postOrder(string $sort): string
    {
        $orders = [
            'created_at_desc' => 'p.created_at DESC, p.id DESC',
            'created_at_asc' => 'p.created_at ASC, p.id ASC',
            'updated_at_desc' => 'p.updated_at DESC, p.id DESC',
            'title_asc' => 'p.title ASC',
            'title_desc' => 'p.title DESC',
            'views_desc' => 'views DESC, p.created_at DESC',
        ];

        return $orders[$sort] ?? $orders['created_at_desc'];
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
