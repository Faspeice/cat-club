# REST API административной панели КэтКлуб

Базовый URL: `/api/admin` (в Docker — `http://localhost:8080/api/admin`).
Формат обмена — JSON, кроме загрузки изображений (`multipart/form-data`).

## Аутентификация

1. `POST /auth/login` с телом `{ "login": "admin", "password": "..." }` возвращает
   короткоживущий `accessToken` (JWT, 15 минут), `refreshToken` (30 дней) и данные
   пользователя.
2. Access-токен передаётся в заголовке:

```http
Authorization: Bearer <accessToken>
```

3. `POST /auth/refresh` с телом `{ "refreshToken": "..." }` ротирует пару токенов.
4. `POST /auth/logout` отзывает текущий access-токен (по `jti`) и все refresh-токены
   пользователя.

JWT подписывается HS256. В полезной нагрузке: `sub`, `role`, `name`, `iat`, `exp`,
`jti`. Роль и блокировка дополнительно проверяются по БД на каждом запросе.

Refresh-токен — случайная строка; в таблице `admin_refresh_tokens` хранится только
её SHA-256. Отозванные access-токены хранятся в `admin_revoked_tokens` до истечения
срока.

## Роли

| Роль | Доступ |
|---|---|
| `user` | публичный сайт; вход в админ-панель запрещён |
| `moderator` | `/stats`, `/posts`, `/topics`, `/events`, `/uploads` |
| `admin` | всё, что доступно модератору, плюс `/users` |

Пользователи с ролью `user` в API админки не допускаются (403). Заблокированный
пользователь не может войти; активные сессии завершаются.

## Формат ответов

Успешный список:

```json
{
  "items": [],
  "total": 13,
  "page": 1,
  "perPage": 8
}
```

Ошибка:

```json
{
  "ok": false,
  "message": "Текст ошибки",
  "errors": { "field": "..." }
}
```

Коды: 200/201 — успех, 401 — нет/просрочен токен, 403 — нет прав или блокировка,
404 — не найдено, 405 — метод не поддерживается, 409 — конфликт, 422 — ошибка
валидации, 503 — БД недоступна.

## Эндпоинты

| Метод | Путь | Доступ | Назначение |
|---|---|---|---|
| GET | `/health` | все | Проверка API |
| POST | `/auth/login` | все | Вход, выдача токенов |
| POST | `/auth/refresh` | все | Обновление пары токенов |
| POST | `/auth/logout` | АМ | Выход |
| GET | `/auth/me` | АМ | Текущий пользователь |
| GET | `/stats` | АМ | Сводка для дашборда |
| GET | `/posts` | АМ | Список постов: `page`, `perPage`, `q`, `status`, `topicId`, `sort` |
| POST | `/posts` | АМ | Создание поста |
| GET | `/posts/{id}` | АМ | Карточка поста |
| PATCH | `/posts/{id}` | АМ | Изменение поста |
| POST | `/posts/{id}/remove` | АМ | Мягкое скрытие: `{ "reason": "..." }` |
| POST | `/posts/{id}/restore` | АМ | Восстановление |
| DELETE | `/posts/{id}` | АМ | Удаление безвозвратно |
| POST | `/uploads` | АМ | Загрузка изображения (поле `file`, до 5 МБ) |
| GET | `/topics` | АМ | Список тем: `page`, `perPage`, `q`, `sort` |
| POST | `/topics` | АМ | Создание темы: `{ "title": "..." }` |
| GET | `/topics/{id}` | АМ | Карточка темы |
| PATCH | `/topics/{id}` | АМ | Изменение темы: `title`, `slug` |
| DELETE | `/topics/{id}` | АМ | Удаление темы без постов (иначе 409) |
| GET | `/events` | АМ | Список событий: `page`, `perPage`, `q`, `scope`, `sort` |
| POST | `/events` | АМ | Создание события |
| GET | `/events/{id}` | АМ | Карточка события |
| PATCH | `/events/{id}` | АМ | Изменение события |
| DELETE | `/events/{id}` | АМ | Удаление события |
| GET | `/users` | А | Список пользователей: `page`, `perPage`, `q`, `role`, `status`, `sort` |
| POST | `/users` | А | Создание пользователя (`nickname`, `email`, `password`, `role`) |
| GET | `/users/{id}` | А | Карточка пользователя |
| PATCH | `/users/{id}/role` | А | Смена роли: `{ "role": "moderator" }` |
| POST | `/users/{id}/ban` | А | Блокировка: `{ "reason": "...", "durationHours": 24 }` |
| DELETE | `/users/{id}/ban` | А | Разблокировка |
| DELETE | `/users/{id}` | А | Удаление пользователя |

Сортировки:

- посты: `created_at_desc`, `created_at_asc`, `updated_at_desc`, `title_asc`,
  `title_desc`, `views_desc`;
- темы: `posts_desc`, `title_asc`, `title_desc`, `created_desc`;
- события: `starts_at_asc`, `starts_at_desc`, `title_asc`, `title_desc`,
  `created_at_desc`;
- пользователи: `created_at_desc`, `created_at_asc`, `nick_asc`, `nick_desc`,
  `posts_desc`.

## Примеры

```bash
# Вход
curl -s -X POST http://localhost:8080/api/admin/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"login":"admin","password":"Admin12345"}'

# Список постов
curl -s 'http://localhost:8080/api/admin/posts?page=1&perPage=8&status=published' \
  -H "Authorization: Bearer $TOKEN"

# Скрыть пост с причиной
curl -s -X POST http://localhost:8080/api/admin/posts/1/remove \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"reason":"Нарушение правил клуба"}'

# Создать событие
curl -s -X POST http://localhost:8080/api/admin/events \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"title":"Встреча клуба","startsAt":"2026-12-27T18:00:00+06:00"}'

# Загрузить изображение
curl -s -X POST http://localhost:8080/api/admin/uploads \
  -H "Authorization: Bearer $TOKEN" \
  -F 'file=@cat.jpg'
```

## Публичный API

Публичные POST-маршруты (`/api/auth/login`, `/api/auth/register`, создание постов,
событий, лайки, комментарии) остаются на `/api/...` и защищены CSRF-токеном.
Для аналитики добавлен `POST /api/posts/view` с телом `{ "postId": 1 }` — его
вызывает IntersectionObserver на публичной ленте, когда карточка появляется в
области просмотра. Учёт просмотров не требует авторизации.

## Безопасность

- все SQL-запросы — подготовленные выражения PDO;
- вывод экранируется в шаблонах и Vue;
- загрузка файлов проверяется через `getimagesize` и белый список MIME;
- пароли хранятся как bcrypt-хеши;
- JWT подписывается секретом из `CATCLUB_JWT_SECRET`;
- CORS разрешает только источники из `CATCLUB_ADMIN_CORS`;
- refresh-токены хранятся в виде SHA-256 и ротируются при обновлении.
