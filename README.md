# КэтКлуб — публичный сайт и API административной панели

Учебный проект «Клуб любителей кошек»: лента, питомцы, форум с комментариями,
события с календарём и REST API для Vue-админки.

Стек: чистый PHP 8.2+ (без фреймворка), PostgreSQL 13+, nginx + php-fpm.
Административная панель — отдельное Vue 3 SPA в соседнем проекте `cat-admin/catclub-admin`.

## Требования

- PHP 8.1+ (желательно 8.2+), расширения `pdo`, `pdo_pgsql`
- PostgreSQL 13+
- nginx + php-fpm (или Apache с `mod_rewrite`, см. `public/.htaccess`)
- Node.js 22+ — только для сборки Vue-админки
- Docker — для быстрого запуска всего стека

## Структура

- `public/` — web root (сюда должен смотреть nginx)
- `public/index.php` — фронт-контроллер публичного сайта
- `public/admin-api.php` — единая точка входа административного REST API
- `app/admin/` — JWT, аутентификация, маршрутизатор и сервисы админ-API
- `app/models/` — модели публичного сайта
- `app/views/` — шаблоны публичного сайта
- `app/db/schema.sql` — схема БД (идемпотентная, подходит для существующей базы)
- `app/db/seed.sql` — минимальные тестовые данные
- `app/db/seed_demo.sql` — демонстрационные данные для отчёта
- `docs/API.md` — описание REST API
- `docs/DEPLOY.md` — развёртывание и настройка окружения
- `tests/api-smoke.mjs` — интеграционная проверка API (43 проверки)
- `docker-compose.yml` — PostgreSQL + php-fpm + nginx

## Настройка БД

1. Создайте БД:

```sql
CREATE DATABASE cat_club;
```

2. Примените схему и сиды:

```bash
psql -d cat_club -f app/db/schema.sql
psql -d cat_club -f app/db/seed.sql
# необязательно: демонстрационные посты, события, просмотры
psql -d cat_club -f app/db/seed_demo.sql
```

Схема добавляет в `users` роль (`user`, `moderator`, `admin`) и поля блокировки,
в `posts` — мягкое удаление (`removed_at`, `removed_reason`), а также таблицы
`post_views`, `admin_refresh_tokens` и `admin_revoked_tokens`.

## Конфиг приложения

Скопируйте `app/config/config.example.php` в `app/config/config.php`. Параметры
читаются из переменных окружения:

| Переменная | Назначение |
|---|---|
| `CATCLUB_DB_DSN` | DSN PostgreSQL |
| `CATCLUB_DB_USER` | пользователь БД |
| `CATCLUB_DB_PASS` | пароль БД |
| `DATABASE_URL` | строка `postgresql://...` (Railway/Heroku), если DSN не задан |
| `PGHOST`, `PGPORT`, `PGDATABASE`, `PGUSER`, `PGPASSWORD` | альтернативный набор |
| `CATCLUB_JWT_SECRET` | секрет подписи JWT (обязательно сменить в продакшене) |
| `CATCLUB_ADMIN_CORS` | разрешённые origin админки через запятую |

`app/config/config.php` **не коммитится** (в `.gitignore`).

## Запуск

### Docker (рекомендуется для быстрого старта)

```bash
docker compose up --build
```

Сайт: `http://localhost:8080`.

PostgreSQL поднимется внутри Docker и автоматически применит `schema.sql` и
`seed.sql`. Для существующей БД примените `schema.sql` вручную (он идемпотентен).

Сброс БД:

```bash
docker compose down -v
docker compose up --build
```

### nginx + php-fpm

Укажите `root` на `public/` (см. `nginx/example.conf`), включите
`try_files $uri $uri/ /index.php?$query_string;`. Для передачи JWT в PHP
обязательно добавьте `fastcgi_param HTTP_AUTHORIZATION $http_authorization;`.

### Apache

В `public/.htaccess` уже включена перезапись на `index.php` и запрет доступа
к служебным каталогам.

## Развёртывание на Railway

- публичный сайт: `Dockerfile.railway` (PHP 8.3 + Apache, слушает `$PORT`);
- админка: отдельный репозиторий `cat-admin/catclub-admin`, Dockerfile с Node + nginx;
- БД: Railway Postgres, в public достаточно `DATABASE_URL=${{Postgres.DATABASE_URL}}`;
- схему применить через `psql "$DATABASE_PUBLIC_URL" -f app/db/schema.sql`.

Подробная пошаговая инструкция — в [`docs/DEPLOY.md`](docs/DEPLOY.md).

## Учётные записи (демо)

| Логин | Пароль | Роль |
|---|---|---|
| `admin` | `Admin12345` | администратор |
| `moderator` | `Moder12345` | модератор |
| `lubluKoshek` | `User12345` | участник |
| `cat_mama_anna` | `User12345` | участник |

Пароли в `seed.sql`/`seed_demo.sql` — учебные, для публичного размещения их нужно
сменить.

## Публичные страницы

- `/` — лента, лайки, комментарии
- `/pets`, `/pets/{id}` — питомцы
- `/events` — события
- `/login`, `/register` — вход и регистрация
- `/robots.txt`, `/sitemap.xml`

## Административный API

Базовый префикс: `/api/admin`. Аутентификация — Bearer JWT (HS256) + refresh-токен.
Подробное описание эндпоинтов: [`docs/API.md`](docs/API.md).

Запуск Vue-админки:

```bash
cd ../cat-admin/catclub-admin
npm install
npm run dev
```

## Проверка API

При запущенном стеке:

```bash
node tests/api-smoke.mjs
```

Скрипт проверяет CORS, JWT, CRUD постов, тем, событий, загрузку изображения,
создание пользователей, смену ролей, блокировку/разблокировку, вход
заблокированного пользователя на публичный сайт и отзыв токена после выхода.

## Безопасность и валидация

- SQL-инъекции: только подготовленные запросы (PDO prepared statements)
- XSS: вывод экранируется в шаблонах и Vue
- CSRF: публичные POST-формы используют токен
- Пароли: `password_hash`/`password_verify` (bcrypt)
- JWT: HMAC-SHA256, короткий access-токен, отзыв по `jti`
- Refresh-токены: в БД хранится только SHA-256, ротация при обновлении
- Роли: `user`, `moderator`, `admin`; управление пользователями — только `admin`
- Блокировка: запрет входа и завершение активных сессий (в том числе публичных)
- Загружаемые файлы: проверка MIME по `getimagesize`, ограничение 5 МБ
- Удаление поста администратором — мягкое (можно восстановить); публичная лента
  и комментарии/лайки скрывают удалённые записи

## Приложения к отчёту

Демонстрационные данные и скриншоты находятся в `app/db/seed_demo.sql` и
`docs/`; отчёт по лабораторным работам №6–11 формируется отдельно.
