/**
 * BraDypUS API client — stateless, JWT-based.
 *
 * Every request carries  Authorization: Bearer <token>.
 *
 * The server also sets a session cookie at login (HttpOnly, SameSite) that it accepts ONLY for
 * reading a file (GET /api/file/{uuid}): that is what lets <img src>, <a href> and PDF viewers
 * show protected files, where no header can be attached. It never authenticates anything else.
 * When the backend is on another origin (VITE_API_BASE) requests are sent with credentials so
 * that cookie can be set and returned.
 *
 * Proactive refresh: if the token has < 30 min left, the client silently
 * calls /api/auth/refresh before the actual request so the user never
 * hits a 401 mid-session.
 *
 * On 401 the token is cleared and the page is redirected to /login.
 *
 * ── URL resolution ──────────────────────────────────────────────────────────
 * All public methods accept a direct REST path and optional params/body.
 * No route map or controller/method translation layer.
 */

import { getToken, setToken, clearToken, needsRefresh, decodePayload } from '@/token'

/**
 * Base URL of the PHP backend.
 * In development (same origin) this is empty, so all paths stay relative.
 * In production with a separate backend, set VITE_API_BASE=https://api.example.com
 */
const API_BASE = import.meta.env.VITE_API_BASE ?? ''

/**
 * Same origin: the browser sends the cookie by itself. Another origin: it must be asked to
 * (and the application must list this origin among its CORS origins, with SameSite=None).
 */
const CREDENTIALS = (() => {
  try {
    return API_BASE && new URL(API_BASE, window.location.origin).origin !== window.location.origin
      ? 'include'
      : 'same-origin'
  } catch {
    return 'same-origin'
  }
})()

/**
 * Resolve a backend-relative asset path to a full URL.
 * Usage: assetUrl('projects/myapp/files/42.jpg')
 *
 * Asset trees (`projects/…`, `cache/…`) already carry the application in the
 * path and are served by their own web-server prefix — they are NOT rewritten
 * here. For backend API endpoints in a browser-native navigation use apiUrl().
 */
export function assetUrl(path) {
  return API_BASE + '/' + path
}

// ── App-scoped path prefix (v5.9.0) ─────────────────────────────────────────
// Application-scoped endpoints are called as `/{app}/api/…`. Only the genuinely
// instance-level endpoints stay at a bare `/api/…` (no app exists / is chosen
// yet). Everything else — including the rest of /api/auth/* (login, register,
// password-reset, refresh, logout, oauth) — is app-scoped; pre-app pages
// (LoginView, OAuthCallbackView) pass the selected app explicitly as
// `/${app}/api/…`, which scopedPath() then leaves untouched.
const GLOBAL_EXACT = new Set([
  '/api/auth/apps',
  '/api/new-app', '/api/new-app/status',
  '/api/info',
])
const PUBLIC_SEGMENTS = new Set(['', 'login', 'oauth-callback', 'new-app'])

function isGlobalPath(path) {
  return GLOBAL_EXACT.has(path.split('?')[0])
}

/** Application name from the current URL, or '' on a public (app-less) route. */
function currentApp() {
  const seg = window.location.pathname.split('/')[1] || ''
  return PUBLIC_SEGMENTS.has(seg) ? '' : seg
}

/** Prefix an API path with the current `/{app}` unless it is app-independent
 *  or the caller already scoped it (`/{app}/api/…`). */
function scopedPath(path) {
  if (isGlobalPath(path)) return path
  if (/^\/[^/]+\/api\//.test(path)) return path
  const app = currentApp()
  return app ? `/${app}${path}` : path
}

/**
 * Absolute URL for a backend endpoint, app-scoped exactly like the api.*
 * helpers. Use for browser-native navigations (window.open) where fetch —
 * and therefore the Authorization header — does not apply.
 *   apiUrl('/api/records/us/export') → `${API_BASE}/paths/api/records/us/export`
 */
export function apiUrl(path) {
  return API_BASE + scopedPath(path.startsWith('/') ? path : '/' + path)
}

/**
 * Append params to a URL as a query string.
 * Handles nested objects recursively using bracket notation so that
 * { filter: { sigla: { _eq: 'IMP001' } } } becomes
 * filter[sigla][_eq]=IMP001 — the format PHP natively parses back to a
 * nested array via $_GET['filter']['sigla']['_eq'].
 */
function appendQuery(url, params, prefix = '') {
  for (const [k, v] of Object.entries(params)) {
    if (v === null || v === undefined) continue
    const key = prefix ? `${prefix}[${k}]` : k
    if (Array.isArray(v)) {
      v.forEach(item => url.searchParams.append(`${key}[]`, item))
    } else if (typeof v === 'object') {
      appendQuery(url, v, key)
    } else {
      url.searchParams.set(key, v)
    }
  }
}

// ── Refresh lock ─────────────────────────────────────────────────────────────
let _refreshPromise = null

async function _doRefresh() {
  if (_refreshPromise) return _refreshPromise
  _refreshPromise = (async () => {
    try {
      const token = getToken()
      if (!token) return
      const url = new URL(API_BASE + scopedPath('/api/auth/refresh'), window.location.origin)
      const res = await fetch(url, {
        headers: { Accept: 'application/json', ..._bearer() },
        credentials: CREDENTIALS,
      })
      if (res.ok) {
        const data = await res.json()
        if (data.token) setToken(data.token)
      } else {
        clearToken()
      }
    } finally {
      _refreshPromise = null
    }
  })()
  return _refreshPromise
}

// ── Auth header ──────────────────────────────────────────────────────────────
function _bearer() {
  const t = getToken()
  return t ? { Authorization: `Bearer ${t}` } : {}
}

// ── 401 handler ──────────────────────────────────────────────────────────────
// Back to the login of the application the session belonged to, with a notice when a session
// existed (it ran out or was revoked), so the user is told why instead of finding a blank page.
function _handle401() {
  const app = decodePayload()?.app
  const had = !!getToken()
  clearToken()
  window.location.assign((app ? `/${app}/login` : '/login') + (had ? '?expired=1' : ''))
}

// ── 409 / major_upgrade_required handler ─────────────────────────────────────
// The server returns 409 with { status:'error', code:'major_upgrade_required' }
// when the app needs a v4→v5 upgrade before any authenticated operation can run.
// We clear the session and send the user back to /login, which already knows how
// to detect the upgrade and guide them through it.
function _handleMajorUpgrade() {
  clearToken()
  window.location.assign('/login')
}

// ── Proactive refresh guard ──────────────────────────────────────────────────
async function _guardRefresh() {
  const t = getToken()
  if (t && needsRefresh(t)) await _doRefresh()
}

// ── Low-level fetch helper ────────────────────────────────────────────────────
/**
 * Fire a fetch request and handle auth / HTTP errors uniformly.
 *
 * @param {string|URL} url
 * @param {string}     httpMethod  e.g. 'GET', 'POST', 'DELETE'
 * @param {Object}     [bodyData]  Plain object for the request body (non-GET)
 * @param {string}     label       Used in error messages, e.g. the path
 * @param {AbortSignal} [signal]   Lets the caller cancel the request
 */
async function _fetch(url, httpMethod, bodyData, label, signal) {
  const headers = { Accept: 'application/json', ..._bearer() }
  const opts    = { method: httpMethod, headers, credentials: CREDENTIALS }
  if (signal) opts.signal = signal

  if (httpMethod !== 'GET' && bodyData && Object.keys(bodyData).length > 0) {
    // Always send JSON — PHP's mergeRequestBody() handles it for all verbs.
    // File uploads go through api.upload() / api.uploadMulti() which use
    // FormData directly; _fetch() never needs FormData.
    opts.body = JSON.stringify(bodyData)
    headers['Content-Type'] = 'application/json'
  }

  const res = await fetch(url, opts)
  if (res.status === 401) { _handle401(); throw new Error('Unauthenticated') }
  if (!res.ok) {
    let body = null
    try { body = await res.json() } catch { /* non-JSON error body */ }
    if (body?.code === 'major_upgrade_required') {
      _handleMajorUpgrade()
      throw new Error('major_upgrade_required')
    }
    if (body?.code === 'app_mismatch') {
      // Session belongs to a different application — recover via re-login.
      _handle401()
      throw new Error('app_mismatch')
    }
    throw new Error(`${label} — HTTP ${res.status}`)
  }
  return res.json()
}

// ── GET ──────────────────────────────────────────────────────────────────────
async function get(path, params = {}) {
  await _guardRefresh()
  const url = new URL(API_BASE + scopedPath(path), window.location.origin)
  appendQuery(url, params)
  return _fetch(url, 'GET', null, path)
}

// ── POST ─────────────────────────────────────────────────────────────────────
async function post(path, body = {}, { signal } = {}) {
  await _guardRefresh()
  const url = new URL(API_BASE + scopedPath(path), window.location.origin)
  return _fetch(url, 'POST', body, path, signal)
}

// ── PUT ──────────────────────────────────────────────────────────────────────
async function put(path, body = {}) {
  await _guardRefresh()
  const url = new URL(API_BASE + scopedPath(path), window.location.origin)
  return _fetch(url, 'PUT', body, path)
}

// ── DELETE ───────────────────────────────────────────────────────────────────
async function _delete(path, body = {}) {
  await _guardRefresh()
  const url = new URL(API_BASE + scopedPath(path), window.location.origin)
  return _fetch(url, 'DELETE', body, path)
}

// ── PATCH ────────────────────────────────────────────────────────────────────
async function patch(path, body = {}) {
  await _guardRefresh()
  const url = new URL(API_BASE + scopedPath(path), window.location.origin)
  return _fetch(url, 'PATCH', body, path)
}

// ── Upload ───────────────────────────────────────────────────────────────────
async function upload(path, file, field = 'file') {
  await _guardRefresh()
  const url = new URL(API_BASE + scopedPath(path), window.location.origin)

  const fd = new FormData()
  fd.append(field, file)

  const res = await fetch(url, {
    method:  'POST',
    headers: { Accept: 'application/json', ..._bearer() },
    body:    fd,
    credentials: CREDENTIALS,
  })
  if (res.status === 401) { _handle401(); throw new Error('Unauthenticated') }
  if (!res.ok) {
    let body = null
    try { body = await res.json() } catch { /* non-JSON error body */ }
    if (body?.code === 'major_upgrade_required') { _handleMajorUpgrade(); throw new Error('major_upgrade_required') }
    if (body?.code === 'app_mismatch')          { _handle401();          throw new Error('app_mismatch') }
    throw new Error(`${path} — HTTP ${res.status}`)
  }
  return res.json()
}

// ── Multi-file upload ─────────────────────────────────────────────────────────
/**
 * Upload multiple files plus optional plain-text fields in a single request.
 *
 * @param {string}  path   REST path, e.g. '/api/import/preview'
 * @param {Object}  files  { fieldName: File, … }
 * @param {Object}  data   { key: value, … }  (plain strings/numbers)
 */
async function uploadMulti(path, files = {}, data = {}) {
  await _guardRefresh()
  const url = new URL(API_BASE + scopedPath(path), window.location.origin)

  const fd = new FormData()
  Object.entries(files).forEach(([k, v]) => { if (v) fd.append(k, v) })
  Object.entries(data).forEach(([k, v]) => fd.append(k, v ?? ''))

  const res = await fetch(url, {
    method:  'POST',
    headers: { Accept: 'application/json', ..._bearer() },
    body:    fd,
    credentials: CREDENTIALS,
  })
  if (res.status === 401) { _handle401(); throw new Error('Unauthenticated') }
  if (!res.ok) {
    let body = null
    try { body = await res.json() } catch { /* non-JSON error body */ }
    if (body?.code === 'major_upgrade_required') { _handleMajorUpgrade(); throw new Error('major_upgrade_required') }
    if (body?.code === 'app_mismatch')          { _handle401();          throw new Error('app_mismatch') }
    throw new Error(`${path} — HTTP ${res.status}`)
  }
  return res.json()
}

// ── Chunked upload ───────────────────────────────────────────────────────────
// The server limits the size of one request, not of a file: large ones go in pieces.
const CHUNK_SIZE = 8 * 1024 * 1024

/**
 * Send a file to /api/upload, to be used by the `upload_id` it returns.
 *
 * @param {File}     file
 * @param {Function} [onProgress] called with the bytes sent so far
 * @returns {Promise<object>} the last response: { status, code, upload_id }
 */
async function uploadChunked(file, onProgress) {
  let res
  let id = ''
  let index = 0
  do {
    const from = index * CHUNK_SIZE
    res = await uploadMulti('/api/upload', { chunk: file.slice(from, from + CHUNK_SIZE) }, { index, upload_id: id })
    if (res.status !== 'success') return res
    id = res.upload_id
    index++
    onProgress?.(Math.min(index * CHUNK_SIZE, file.size))
  } while (index * CHUNK_SIZE < file.size)
  return res
}

/**
 * The body of an authenticated request, to be shown by the page (an <img> cannot send the Authorization
 * header): a GET, or a POST when there is a body. Throws the error code when the answer is the JSON of
 * an error.
 */
async function getBlob(path, body) {
  await _guardRefresh()
  const res = await fetch(apiUrl(path), body === undefined
    ? { headers: { ..._bearer() }, credentials: CREDENTIALS }
    : { method: 'POST', headers: { ..._bearer(), 'Content-Type': 'application/json' }, body: JSON.stringify(body), credentials: CREDENTIALS })
  if (res.status === 401) { _handle401(); throw new Error('Unauthenticated') }
  if (!res.ok || res.headers.get('Content-Type')?.includes('application/json')) {
    let body = null
    try { body = await res.json() } catch { /* non-JSON error body */ }
    throw new Error(body?.code ?? `${path} — HTTP ${res.status}`)
  }
  return res.blob()
}

// ── Authenticated file download ──────────────────────────────────────────────
/**
 * Download a file from an endpoint that answers with Content-Disposition.
 * A browser-native navigation (window.open) cannot send the Authorization
 * header, so the file is fetched with the Bearer token and saved from a blob.
 *
 * @param {string} path      REST path, optionally with a query string
 * @param {string} [fallbackName] used when the response has no filename
 * @param {{ binary?: boolean }} [options] binary: the file is never JSON, so a JSON answer is an error
 * @returns {Promise<Headers>} the headers of the answer, for what the server says besides the file
 */
async function download(path, fallbackName = 'download', { binary = false } = {}) {
  await _guardRefresh()
  const res = await fetch(apiUrl(path), { headers: { ..._bearer() }, credentials: CREDENTIALS })
  if (res.status === 401) { _handle401(); throw new Error('Unauthenticated') }
  if (!res.ok || (binary && res.headers.get('Content-Type')?.includes('application/json'))) {
    let body = null
    try { body = await res.json() } catch { /* non-JSON error body */ }
    throw new Error(body?.code ?? `${path} — HTTP ${res.status}`)
  }
  const blob = await res.blob()
  const name = (res.headers.get('Content-Disposition') ?? '')
    .match(/filename\*?=(?:UTF-8'')?"?([^";\r\n]+)"?/i)?.[1]
  const objUrl = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = objUrl
  a.download = name ? decodeURIComponent(name) : fallbackName
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(objUrl), 1000)
  return res.headers
}

// ── Response helper ──────────────────────────────────────────────────────────
/**
 * Canonical way to turn any API response into a translated human string.
 *
 * API contract: { status: 'success'|'error', code: string, text?: string, ...extra }
 *
 * `code` is the i18n key used for toast detail / error messages.
 * Always use this function rather than reading res.code directly in components.
 */
function responseMessage(res, t, ...args) {
  const key = res?.code
  if (!key) return ''
  if (key === 'db_error') return `${t('db_error')}: ${res.detail ?? ''}`
  // Message raised on purpose by a database trigger (SIGNAL / RAISE EXCEPTION):
  // `detail` is either a translation key the app knows or plain text.
  if (key === 'db_rule_violation') return res.detail ? t(res.detail) : t(key)
  // A constraint of the database refused the save (not null, unique, foreign key, check, bad
  // value): the field is named when the server knew it.
  if (key.startsWith('db_') && res.label) return `${t(key)}: ${res.label}`
  return t(key, ...args)
}

/**
 * Serialise a Directus-style filter object to a URLSearchParams with bracket
 * notation — useful for building GET export URLs that include an active filter.
 *
 * filterToSearchParams({ sigla: { _eq: 'X' } })
 * → URLSearchParams { 'filter[sigla][_eq]': 'X' }
 */
export function filterToSearchParams(filter, extraParams = {}) {
  const url = new URL('http://x')
  if (filter) appendQuery(url, { filter })
  Object.entries(extraParams).forEach(([k, v]) => {
    if (v !== null && v !== undefined) url.searchParams.set(k, v)
  })
  return url.searchParams
}

export const api = { get, post, put, delete: _delete, patch, upload, uploadMulti, uploadChunked, getBlob, download, responseMessage }
