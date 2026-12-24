# Развёртывание КэтКлуб

Документ описывает локальный запуск, подготовку production-окружения и публикацию
публичного сайта и Vue-админки. Все команды приведены для Linux-хостинга; на
Windows используйте те же действия в WSL/Docker.

## 1. Состав проекта

| Компонент | Каталог | Технология |
|---|---|---|
| Публичный сайт и API | `сat-club-frontend/` | PHP 8.2, PostgreSQL, nginx/Apache |
| Админ-панель | `cat-admin/catclub-admin/` | Vue 3, Vite, Pinia, Vue Router, Chart.js |
| БД | `app/db/` | PostgreSQL 16 |

Обе части используют одну БД `cat_club`. API админки входит в PHP-проект и доступен
по `/api/admin`.

## 2. Переменные окружения

Для PHP-контейнера/хостинга:

```env
CATCLUB_DB_DSN=pgsql:host=db;port=5432;dbname=cat_club
CATCLUB_DB_USER=postgres
CATCLUB_DB_PASS=postgres
CATCLUB_JWT_SECRET=<длинная случайная строка>
CATCLUB_ADMIN_CORS=https://admin.example.com,http://localhost:5173
```

Вместо `CATCLUB_DB_*` можно задать строку Railway/Heroku-формата:

```env
DATABASE_URL=postgresql://postgres:password@host:5432/railway
```

или отдельные переменные `PGHOST`, `PGPORT`, `PGDATABASE`, `PGUSER`,
`PGPASSWORD`. Приоритет такой: `CATCLUB_DB_DSN`, затем `DATABASE_URL`, затем
`PG*`. Конфигурация читается в `app/config/env.php`.

Для сборки Vue-админки (`cat-admin/catclub-admin/.env.production`):

```env
VITE_API_URL=https://example.com/api/admin
VITE_PUBLIC_URL=https://example.com/
```

`CATCLUB_JWT_SECRET` обязательно смените на уникальное значение. Не храните его в
репозитории.

## 3. База данных

```bash
psql -d cat_club -f app/db/schema.sql
psql -d cat_club -f app/db/seed.sql
```

`schema.sql` идемпотентен: `CREATE TABLE IF NOT EXISTS`, `ALTER TABLE ... ADD COLUMN
IF NOT EXISTS`, проверка ограничения через `DO $$ ... $$`. Его можно применять к
существующей базе. Демонстрационные данные:

```bash
psql -d cat_club -f app/db/seed_demo.sql
```

## 4. Локальный запуск через Docker

```bash
docker compose up --build -d
docker compose ps
```

- сайт: `http://localhost:8080`
- админка: `http://localhost:5173` (запускается отдельно, см. ниже)
- PostgreSQL: `localhost:5435`

Запуск админки:

```bash
cd ../cat-admin/catclub-admin
npm install
npm run dev
```

Проверка API:

```bash
cd ../сat-club-frontend
node tests/api-smoke.mjs
```

## 5. Production: PHP + nginx

Для одного контейнера (Railway, Render, любой Docker-хостинг) используйте
`Dockerfile.railway`: он собирает PHP 8.3 + Apache, ставит `pdo_pgsql`, включает
`mod_rewrite`, направляет DocumentRoot на `public/` и слушает порт из `$PORT`.
Для привычной связки nginx + php-fpm используйте `Dockerfile` и конфиг ниже.

1. Web-root должен указывать на `public/`.
2. В конфиге nginx должны быть ЧПУ и передача заголовка Authorization:

```nginx
server {
    listen 80;
    server_name example.com;
    root /var/www/catclub/public;
    index index.php;
    client_max_body_size 8m;

    location /assets/ {
        try_files $uri =404;
        expires 30d;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }

    location ~ ^/(app|docker|nginx|tests|docs)/ {
        return 403;
    }
}
```

3. Для Apache используйте `public/.htaccess` (перезапись на `index.php`) и
   `AllowOverride All`.
4. `public/.user.ini` задаёт лимиты загрузки 8 МБ и `post_max_size = 10M`,
   отключает `display_errors`, включает `session.cookie_httponly` и `SameSite=Lax`.
   Если хостинг не читает `.user.ini`, продублируйте значения в php.ini/панели.
5. Загруженные изображения должны быть доступны по `/uploads/...` и находиться в
   `public/uploads` (каталог должен быть доступен php-fpm на запись).
6. HTTPS: включите TLS на прокси/хостинге и передавайте `X-Forwarded-Proto`, если
   сайт работает за reverse proxy.

## 6. Сборка Vue-админки

```bash
cd cat-admin/catclub-admin
npm ci
npm run build
```

Результат — `dist/`. Это статические файлы, их можно разместить:

- на отдельном поддомене `admin.example.com`;
- в каталоге `/admin/` основного сайта через `alias`/`try_files` с fallback на
  `index.html` (history mode Vue Router).

При размещении в подкаталоге задайте `base` в Vite и `createWebHistory` с тем же
базовым путём. В текущей конфигурации админка рассчитана на отдельный домен/порт.
Не забудьте добавить origin админки в `CATCLUB_ADMIN_CORS` и адрес API в
`VITE_API_URL` **до сборки** — Vite подставляет переменные на этапе `build`.

Пример nginx для статики админки:

```nginx
server {
    listen 80;
    server_name admin.example.com;
    root /var/www/catclub-admin/dist;
    index index.html;

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

## 7. Публикация на Railway

В проекте три сервиса: **Postgres**, **public** (публичный сайт и API) и **admin**
(Vue-админка). В каждом репозитории есть `railway.toml`, поэтому Railway сам
выбирает нужный Dockerfile: `Dockerfile.railway` для public и `Dockerfile` для
admin. Если сервис создан раньше, проверьте в Settings → Build:
Dockerfile Path.

### 7.1. Postgres

1. Добавьте сервис PostgreSQL.
2. Откройте Variables. Railway уже создал пользователя и базу:
   `PGUSER` (обычно `postgres`), `PGPASSWORD` (сгенерированный пароль),
   `PGDATABASE` (обычно `railway`), `PGHOST`, `PGPORT`, `DATABASE_URL`.
3. Для внешнего применения схемы используйте `DATABASE_PUBLIC_URL` из Connect.
   Внутренний backend использует `DATABASE_URL`.

### 7.2. Public: публичный сайт и API

1. Подключите репозиторий `сat-club-frontend`.
2. Railway применит `railway.toml` → `Dockerfile.railway`.
3. В Settings → Variables задайте:

```env
DATABASE_URL=${{Postgres.DATABASE_URL}}
CATCLUB_JWT_SECRET=<длинная случайная строка>
CATCLUB_ADMIN_CORS=https://<домен-админки>.up.railway.app
```

`Postgres` замените на точное имя сервиса БД. Вместо `DATABASE_URL` можно
задать `CATCLUB_DB_DSN`, `CATCLUB_DB_USER` и `CATCLUB_DB_PASS` через
`${{Postgres.PGHOST}}`, `${{Postgres.PGUSER}}` и т. д.

4. Сгенерируйте публичный домен (Settings → Networking → Generate Domain).
5. Примените схему к Railway Postgres:

```bash
psql "$DATABASE_PUBLIC_URL" -f app/db/schema.sql
psql "$DATABASE_PUBLIC_URL" -f app/db/seed.sql
```

`DATABASE_PUBLIC_URL` берётся в Connect у Postgres. `seed.sql` создаёт
демо-аккаунты `admin/Admin12345` и `moderator/Moder12345` — пароли смените
после первого входа.

### 7.3. Admin: Vue-админка

1. Подключите репозиторий `cat-admin`.
2. Railway применит `Dockerfile` (Node-сборка + nginx). Если сервис смотрит
   на корень репозитория, используется корневой Dockerfile; альтернативно
   можно задать Root Directory = `catclub-admin` и Dockerfile = `Dockerfile`
   внутри него.
3. В Variables задайте **до сборки**:

```env
VITE_API_URL=https://<домен-public>.up.railway.app/api/admin
VITE_PUBLIC_URL=https://<домен-public>.up.railway.app/
```

Это build-time-переменные: после изменения нужен Redeploy.
4. Сгенерируйте домен админки.
5. Вернитесь в public и добавьте этот домен в `CATCLUB_ADMIN_CORS`
   (протокол и домен, без пути), затем передеплойте public.

### 7.4. Порядок действий

1. Postgres → скопировать/проверить `DATABASE_URL`.
2. Создать public и admin, сгенерировать оба домена.
3. В public прописать `DATABASE_URL`, `CATCLUB_JWT_SECRET`,
   `CATCLUB_ADMIN_CORS`; в admin — `VITE_API_URL`, `VITE_PUBLIC_URL`.
4. Применить `schema.sql` и `seed.sql`.
5. Передеплоить public (CORS) и admin (build-time URL).
6. Проверить:
   - `GET https://<public>/` — публичная лента;
   - `GET https://<public>/api/admin/health` — `{"ok":true,...}`;
   - вход в админку под `admin`;
   - создание/скрытие поста, событие, бан и разбан пользователя.

Оба контейнера слушают `$PORT`, который Railway передаёт автоматически.

## 8. Контрольный список приёмки

- [ ] схема применена, роли и таблицы аналитики существуют;
- [ ] публичный сайт открывается, лента и события читаются из БД;
- [ ] админка входит под администратором и модератором;
- [ ] модератор не видит раздел «Пользователи» и получает 403 от `/users`;
- [ ] пост скрывается, исчезает из публичной ленты и восстанавливается;
- [ ] тема с постами не удаляется (409), тема без постов удаляется;
- [ ] событие создаётся, редактируется и удаляется;
- [ ] заблокированный пользователь не входит на сайт;
- [ ] после выхода access-токен не принимается;
- [ ] `node tests/api-smoke.mjs` — все проверки пройдены.
