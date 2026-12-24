#!/usr/bin/env node
/**
 * Интеграционная проверка административного API и связки с публичным сайтом.
 *
 * Требуется запущенный стек: docker compose up -d.
 * Запуск: node tests/api-smoke.mjs
 * Переменные: API_URL, PUBLIC_URL, ADMIN_LOGIN, ADMIN_PASSWORD.
 */

const API_URL = process.env.API_URL || 'http://localhost:8080/api/admin'
const PUBLIC_URL = process.env.PUBLIC_URL || 'http://localhost:8080'
const ADMIN_LOGIN = process.env.ADMIN_LOGIN || 'admin'
const ADMIN_PASSWORD = process.env.ADMIN_PASSWORD || 'Admin12345'

const suffix = Date.now().toString(36)
const state = {
  adminToken: null,
  postId: null,
  topicId: null,
  eventId: null,
  userIds: [],
}
let passed = 0

function assert(condition, message) {
  if (!condition) throw new Error(message)
  passed += 1
  console.log(`  ✓ ${message}`)
}

async function call(method, path, { token, body, headers = {}, form } = {}) {
  const finalHeaders = { ...headers }
  if (token) finalHeaders.Authorization = `Bearer ${token}`
  let payload
  if (form) {
    payload = form
  } else if (body !== undefined) {
    finalHeaders['Content-Type'] = 'application/json'
    payload = JSON.stringify(body)
  }
  const response = await fetch(`${API_URL}${path}`, {
    method,
    headers: finalHeaders,
    body: payload,
    redirect: 'manual',
  })
  const text = await response.text()
  let data = null
  try {
    data = text ? JSON.parse(text) : null
  } catch {
    data = text
  }
  return { status: response.status, data, headers: response.headers }
}

class CookieClient {
  constructor(base) {
    this.base = base
    this.cookies = new Map()
  }

  cookieHeader() {
    return [...this.cookies.entries()].map(([k, v]) => `${k}=${v}`).join('; ')
  }

  async request(path, options = {}) {
    const headers = { ...(options.headers || {}) }
    if (this.cookies.size) headers.Cookie = this.cookieHeader()
    const response = await fetch(this.base + path, { ...options, headers, redirect: 'manual' })
    const setCookies =
      typeof response.headers.getSetCookie === 'function' ? response.headers.getSetCookie() : []
    for (const line of setCookies) {
      const [pair] = line.split(';')
      const index = pair.indexOf('=')
      if (index > 0) this.cookies.set(pair.slice(0, index), pair.slice(index + 1))
    }
    return response
  }

  async csrf() {
    const response = await this.request('/login', { headers: { Accept: 'text/html' } })
    const html = await response.text()
    const match = html.match(/name="csrf_token"\s+value="([^"]+)"/)
    if (!match) throw new Error('Не удалось получить CSRF-токен публичной формы')
    return match[1]
  }

  async publicLogin(nick, password) {
    const token = await this.csrf()
    const form = new URLSearchParams({
      csrf_token: token,
      nick,
      password,
    })
    const response = await this.request('/api/auth/login', {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/x-www-form-urlencoded',
      },
      body: form.toString(),
    })
    const text = await response.text()
    let data = null
    try {
      data = text ? JSON.parse(text) : null
    } catch {
      data = text
    }
    return { status: response.status, data }
  }
}

async function main() {
  console.log(`API: ${API_URL}`)

  console.log('\nПубличный сайт и CORS')
  const health = await call('GET', '/health')
  assert(health.status === 200 && health.data?.ok === true, 'GET /health возвращает 200')
  const preflight = await call('OPTIONS', '/health', {
    headers: {
      Origin: 'http://localhost:5173',
      'Access-Control-Request-Method': 'GET',
    },
  })
  assert(preflight.status === 204, 'CORS preflight возвращает 204')
  assert(
    preflight.headers.get('access-control-allow-origin') === 'http://localhost:5173',
    'CORS разрешает origin http://localhost:5173',
  )
  const noAuth = await call('GET', '/stats')
  assert(noAuth.status === 401, 'GET /stats без токена возвращает 401')

  console.log('\nАвторизация')
  const badLogin = await call('POST', '/auth/login', {
    body: { login: ADMIN_LOGIN, password: 'wrong-password' },
  })
  assert(badLogin.status === 401, 'Неверный пароль возвращает 401')
  const login = await call('POST', '/auth/login', {
    body: { login: ADMIN_LOGIN, password: ADMIN_PASSWORD },
  })
  assert(login.status === 200 && login.data.accessToken, 'Вход администратора выдаёт accessToken')
  assert(Boolean(login.data.refreshToken), 'Вход администратора выдаёт refreshToken')
  state.adminToken = login.data.accessToken
  const me = await call('GET', '/auth/me', { token: state.adminToken })
  assert(me.status === 200 && me.data.role === 'admin', 'GET /auth/me возвращает администратора')

  const refreshed = await call('POST', '/auth/refresh', {
    body: { refreshToken: login.data.refreshToken },
  })
  assert(
    refreshed.status === 200 && refreshed.data.accessToken && refreshed.data.refreshToken,
    'POST /auth/refresh выдаёт новую пару токенов',
  )
  state.adminToken = refreshed.data.accessToken
  const meAfterRefresh = await call('GET', '/auth/me', { token: state.adminToken })
  assert(meAfterRefresh.status === 200, 'Новый access-токен принимается API')
  const reusedRefresh = await call('POST', '/auth/refresh', {
    body: { refreshToken: login.data.refreshToken },
  })
  assert(reusedRefresh.status === 401, 'Старый refresh-токен отзывается после ротации')

  console.log('\nСтатистика и CRUD')
  const stats = await call('GET', '/stats', { token: state.adminToken })
  assert(stats.status === 200 && stats.data.counts.users > 0, 'GET /stats возвращает сводку')
  assert(Array.isArray(stats.data.postsByMonth), 'Статистика содержит ряды по месяцам')

  const topic = await call('POST', '/topics', {
    token: state.adminToken,
    body: { title: `Smoke topic ${suffix}` },
  })
  assert(topic.status === 201 && topic.data.id, 'POST /topics создаёт тему')
  state.topicId = topic.data.id
  const topicUpdated = await call('PATCH', `/topics/${state.topicId}`, {
    token: state.adminToken,
    body: { title: `Smoke topic updated ${suffix}` },
  })
  assert(topicUpdated.status === 200 && topicUpdated.data.title.includes('updated'), 'PATCH /topics меняет тему')

  const post = await call('POST', '/posts', {
    token: state.adminToken,
    body: {
      title: `Smoke post ${suffix}`,
      body: 'Проверка создания поста через API.',
      topicId: state.topicId,
      photoUrl: '',
    },
  })
  assert(post.status === 201 && post.data.id, 'POST /posts создаёт пост')
  state.postId = post.data.id
  const postUpdated = await call('PATCH', `/posts/${state.postId}`, {
    token: state.adminToken,
    body: { title: `Smoke post updated ${suffix}` },
  })
  assert(postUpdated.status === 200 && postUpdated.data.title.includes('updated'), 'PATCH /posts меняет пост')

  const conflict = await call('DELETE', `/topics/${state.topicId}`, { token: state.adminToken })
  assert(conflict.status === 409, 'DELETE /topics возвращает 409, пока есть связанные посты')

  const removed = await call('POST', `/posts/${state.postId}/remove`, {
    token: state.adminToken,
    body: { reason: 'Проверка скрытия' },
  })
  assert(removed.status === 200 && removed.data.status === 'removed', 'POST /posts/{id}/remove скрывает пост')
  const restored = await call('POST', `/posts/${state.postId}/restore`, { token: state.adminToken })
  assert(restored.status === 200 && restored.data.status === 'published', 'POST /posts/{id}/restore возвращает пост')
  const deletedPost = await call('DELETE', `/posts/${state.postId}`, { token: state.adminToken })
  assert(deletedPost.status === 200, 'DELETE /posts удаляет пост')
  state.postId = null
  const deletedTopic = await call('DELETE', `/topics/${state.topicId}`, { token: state.adminToken })
  assert(deletedTopic.status === 200, 'DELETE /topics удаляет тему без постов')
  state.topicId = null

  const event = await call('POST', '/events', {
    token: state.adminToken,
    body: {
      title: `Smoke event ${suffix}`,
      body: 'Проверка событий',
      place: 'Тестовое место',
      startsAt: new Date(Date.now() + 86400000).toISOString(),
      endsAt: new Date(Date.now() + 90000000).toISOString(),
    },
  })
  assert(event.status === 201 && event.data.id, 'POST /events создаёт событие')
  state.eventId = event.data.id
  const eventUpdated = await call('PATCH', `/events/${state.eventId}`, {
    token: state.adminToken,
    body: { place: 'Обновлённое место' },
  })
  assert(eventUpdated.status === 200 && eventUpdated.data.place === 'Обновлённое место', 'PATCH /events меняет событие')
  const eventDeleted = await call('DELETE', `/events/${state.eventId}`, { token: state.adminToken })
  assert(eventDeleted.status === 200, 'DELETE /events удаляет событие')
  state.eventId = null

  console.log('\nЗагрузка изображения')
  const png = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
    'base64',
  )
  const form = new FormData()
  form.append('file', new Blob([png], { type: 'image/png' }), 'smoke.png')
  const upload = await call('POST', '/uploads', { token: state.adminToken, form })
  assert(upload.status === 201 && String(upload.data.url).startsWith('/uploads/'), 'POST /uploads сохраняет изображение')

  console.log('\nПользователи, роли и бан')
  const userNick = `smoke_user_${suffix}`
  const createdUser = await call('POST', '/users', {
    token: state.adminToken,
    body: {
      nickname: userNick,
      email: `smoke_${suffix}@catclub.ru`,
      password: 'SmokeUser12345',
      role: 'user',
    },
  })
  assert(createdUser.status === 201 && createdUser.data.id, 'POST /users создаёт пользователя')
  state.userIds.push(createdUser.data.id)
  const publicClient = new CookieClient(PUBLIC_URL)
  const publicLogin = await publicClient.publicLogin(userNick, 'SmokeUser12345')
  assert(publicLogin.status === 200, 'Созданный пользователь входит на публичный сайт')
  const banned = await call('POST', `/users/${createdUser.data.id}/ban`, {
    token: state.adminToken,
    body: { reason: 'Проверка блокировки', durationHours: 24 },
  })
  assert(banned.status === 200 && banned.data.status === 'banned', 'POST /users/{id}/ban блокирует пользователя')
  const blockedLogin = await publicClient.publicLogin(userNick, 'SmokeUser12345')
  assert(blockedLogin.status === 403, 'Заблокированный пользователь не может войти на сайт')
  const unbanned = await call('DELETE', `/users/${createdUser.data.id}/ban`, { token: state.adminToken })
  assert(unbanned.status === 200 && unbanned.data.status === 'active', 'DELETE /users/{id}/ban разблокирует пользователя')
  const loginAgain = await publicClient.publicLogin(userNick, 'SmokeUser12345')
  assert(loginAgain.status === 200, 'После разблокировки вход снова доступен')

  const roleChanged = await call('PATCH', `/users/${createdUser.data.id}/role`, {
    token: state.adminToken,
    body: { role: 'moderator' },
  })
  assert(roleChanged.status === 200 && roleChanged.data.role === 'moderator', 'PATCH /users/{id}/role меняет роль')

  const moderatorLogin = await call('POST', '/auth/login', {
    body: { login: userNick, password: 'SmokeUser12345' },
  })
  assert(moderatorLogin.status === 200, 'Модератор входит в административную панель')
  const modUsers = await call('GET', '/users', { token: moderatorLogin.data.accessToken })
  assert(modUsers.status === 403, 'Модератору запрещён GET /users')
  const modPosts = await call('GET', '/posts', { token: moderatorLogin.data.accessToken })
  assert(modPosts.status === 200, 'Модератору доступен GET /posts')
  const logout = await call('POST', '/auth/logout', {
    token: moderatorLogin.data.accessToken,
    body: { refreshToken: moderatorLogin.data.refreshToken },
  })
  assert(logout.status === 200, 'POST /auth/logout завершает сессию')
  const afterLogout = await call('GET', '/auth/me', { token: moderatorLogin.data.accessToken })
  assert(afterLogout.status === 401, 'Access-токен отзывается после выхода')

  const deletedUser = await call('DELETE', `/users/${createdUser.data.id}`, { token: state.adminToken })
  assert(deletedUser.status === 200, 'DELETE /users удаляет пользователя')
  state.userIds = state.userIds.filter((id) => id !== createdUser.data.id)

  const adminNick = `smoke_admin_${suffix}`
  const tempAdmin = await call('POST', '/users', {
    token: state.adminToken,
    body: {
      nickname: adminNick,
      email: `smoke_admin_${suffix}@catclub.ru`,
      password: 'SmokeAdmin12345',
      role: 'admin',
    },
  })
  assert(tempAdmin.status === 201, 'POST /users создаёт временного администратора')
  state.userIds.push(tempAdmin.data.id)
  const tempAdminLogin = await call('POST', '/auth/login', {
    body: { login: adminNick, password: 'SmokeAdmin12345' },
  })
  assert(tempAdminLogin.status === 200, 'Временный администратор входит в панель')
  await call('POST', '/auth/logout', {
    token: tempAdminLogin.data.accessToken,
    body: { refreshToken: tempAdminLogin.data.refreshToken },
  })
  const revoked = await call('GET', '/auth/me', { token: tempAdminLogin.data.accessToken })
  assert(revoked.status === 401, 'После выхода JWT отозван')
  const deleteTempAdmin = await call('DELETE', `/users/${tempAdmin.data.id}`, { token: state.adminToken })
  assert(deleteTempAdmin.status === 200, 'Временный администратор удалён')
  state.userIds = state.userIds.filter((id) => id !== tempAdmin.data.id)

  console.log(`\nИтого пройдено проверок: ${passed}`)
}

main()
  .catch(async (error) => {
    console.error(`\n✗ ${error.message}`)
    if (state.adminToken) {
      console.error('Пробую выполнить очистку…')
      if (state.postId) await call('DELETE', `/posts/${state.postId}`, { token: state.adminToken }).catch(() => {})
      if (state.eventId) await call('DELETE', `/events/${state.eventId}`, { token: state.adminToken }).catch(() => {})
      if (state.topicId) await call('DELETE', `/topics/${state.topicId}`, { token: state.adminToken }).catch(() => {})
      for (const id of state.userIds) {
        await call('DELETE', `/users/${id}`, { token: state.adminToken }).catch(() => {})
      }
    }
    process.exitCode = 1
  })
