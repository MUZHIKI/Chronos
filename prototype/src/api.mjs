const API = '/api/v1';
let token;

class ApiError extends Error {
  constructor(response, data) {
    const details = data?.error;
    const field = Object.keys(details?.fields ?? {})[0];
    const fields = {
      email: 'email', password: 'пароль', title: 'название', description: 'описание', due_date: 'срок',
      estimate_minutes: 'оценку (положительное значение с шагом 0,25 ч)', days: 'дневной план (шаг 0,25 ч)',
      intervals: 'границы интервалов (шаг 15 мин)', change: 'данные разового изменения',
      start_minute: 'начало интервала', end_minute: 'конец интервала', start_at: 'дату и время начала',
      end_at: 'дату и время окончания',
    };
    const label = fields[field?.split('.')[0]];
    super(label ? `Проверьте ${label}.` : details?.message || 'Сервер не смог обработать запрос.');
    this.status = response.status;
    this.code = details?.code;
    this.retryAfter = Number(response.headers.get('Retry-After')) || 0;
  }
}

async function fetchJson(path, options) {
  let response;
  try {
    response = await fetch(API + path, { ...options, signal: AbortSignal.timeout(path.startsWith('/ai/') ? 30000 : 10000) });
  } catch {
    throw new Error('Сервер не ответил. Проверьте соединение и актуальные данные перед повтором.');
  }
  const data = response.status === 204 ? null : await response.json().catch(() => null);
  if (!response.ok) throw new ApiError(response, data);
  return data;
}

async function csrf() {
  if (!token) token = (await api('/csrf')).token;
  return token;
}

export async function api(path, { method = 'GET', body, key, retry = true } = {}) {
  const changes = method !== 'GET';
  const headers = { Accept: 'application/json' };
  if (changes) headers['X-CSRF-TOKEN'] = await csrf();
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (key) headers['Idempotency-Key'] = key;

  try {
    const data = await fetchJson(path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    if (changes && (path === '/session' || path === '/invitations/accept')) token = null;
    return data;
  } catch (error) {
    if (changes && retry && error.status === 419) {
      token = null;
      return api(path, { method, body, key, retry: false });
    }
    throw error;
  }
}

export function endpoint(path, query) {
  const pairs = Object.entries(query).filter(([, value]) => value !== '' && value != null);
  return pairs.length ? path + '?' + new URLSearchParams(pairs) : path;
}

export async function allPages(path, query = {}) {
  const data = [];
  let page = 1;
  let revision;
  for (;;) {
    const batch = await api(endpoint(path, { ...query, page, per_page: 100 }));
    if (page > 1 && batch.revision !== revision) return { data: [], revision: null };
    data.push(...batch.data);
    revision = batch.revision;
    if (page++ >= batch.last_page) return { data, revision };
  }
}
