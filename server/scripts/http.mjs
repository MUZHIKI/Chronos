export class Session {
  #cookies = new Map();
  #csrf;

  constructor(origin) {
    this.origin = origin;
  }

  async call(path, { method = 'GET', body, headers = {} } = {}) {
    const response = await fetch(this.origin + '/api/v1' + path, {
      method,
      signal: AbortSignal.timeout(7000),
      headers: {
        Accept: 'application/json',
        Cookie: Array.from(this.#cookies, entry => entry.join('=')).join('; '),
        ...this.#csrf && { 'X-CSRF-TOKEN': this.#csrf },
        ...body && { 'Content-Type': 'application/json' },
        ...headers,
      },
      body: body && JSON.stringify(body),
    });
    for (const cookie of response.headers.getSetCookie()) {
      const pair = cookie.split(';', 1)[0];
      const index = pair.indexOf('=');
      this.#cookies.set(pair.slice(0, index), pair.slice(index + 1));
    }
    const raw = await response.text();
    let data = null;
    try {
      data = raw ? JSON.parse(raw) : null;
    } catch {
      data = { unparseable: raw.slice(0, 120) };
    }
    return { status: response.status, headers: response.headers, data };
  }

  async signIn(email, password) {
    this.#csrf = (await this.expect('/csrf', 200)).token;
    const user = await this.expect('/session', 200, { method: 'POST', body: { email, password } });
    this.#csrf = (await this.expect('/csrf', 200)).token;
    return user;
  }

  async expect(path, status, options) {
    const result = await this.call(path, options);
    if (result.status !== status) {
      throw new RequestError(path, result.status, result.data);
    }
    return result.data;
  }
}

export class RequestError extends Error {
  constructor(path, status, data) {
    super(`${path} → HTTP ${status} ${data?.error?.code ?? ''}`);
    this.status = status;
  }
}
