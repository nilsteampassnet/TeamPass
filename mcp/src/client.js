// Minimal TeamPass REST API client: authenticates with login + password + API key,
// keeps the short-lived JWT in memory and renews it before it expires (or once
// after a 401). Credentials and tokens never appear in thrown errors.

const RENEW_MARGIN_MS = 60_000;
const MAX_ERROR_TEXT = 300;

export class TeamPassError extends Error {
  constructor(status, message, code) {
    super(message);
    this.name = "TeamPassError";
    this.status = status;
    this.code = code;
  }
}

/** Normalizes TEAMPASS_URL to the API entry point (…/api/index.php). */
export function apiBaseUrl(raw, { allowHttp = false } = {}) {
  if (!raw) throw new TeamPassError(0, "TEAMPASS_URL is not set", "config");
  let url;
  try {
    url = new URL(raw);
  } catch {
    throw new TeamPassError(0, "TEAMPASS_URL is not a valid URL", "config");
  }
  if (url.protocol !== "https:" && !(allowHttp && url.protocol === "http:")) {
    throw new TeamPassError(0, "TEAMPASS_URL must use https", "config");
  }
  url.search = "";
  url.hash = "";
  let path = url.pathname.replace(/\/+$/, "");
  if (!/\/api\/index\.php$/.test(path)) path += "/api/index.php";
  url.pathname = path;
  return url.toString();
}

/** Reads the exp claim (seconds) of a JWT without verifying it; null when absent. */
export function jwtExpiryMs(token) {
  const part = String(token).split(".")[1];
  if (!part) return null;
  try {
    const payload = JSON.parse(Buffer.from(part, "base64url").toString("utf8"));
    return typeof payload.exp === "number" ? payload.exp * 1000 : null;
  } catch {
    return null;
  }
}

/** Replaces every known secret value in a text with "***". */
export function scrub(text, secrets) {
  let out = String(text ?? "");
  for (const s of secrets) {
    if (typeof s === "string" && s.length >= 4) out = out.split(s).join("***");
  }
  return out.replace(/\beyJ[\w-]+\.[\w-]+\.[\w-]+/g, "***");
}

const STATUS_HINTS = {
  401: "authentication refused: check TEAMPASS_LOGIN, TEAMPASS_PASSWORD and TEAMPASS_APIKEY",
  403: "permission denied for the API user",
  404: "not found",
  409: "conflict: the item changed on the server since the given revision",
  429: "rate limited by the server; retry later",
};

export class TeamPassClient {
  constructor({ url, login, password, apiKey, allowHttp = false, fetchImpl = globalThis.fetch, now = Date.now }) {
    this.base = apiBaseUrl(url, { allowHttp });
    if (!login || !password || !apiKey) {
      throw new TeamPassError(0, "TEAMPASS_LOGIN, TEAMPASS_PASSWORD and TEAMPASS_APIKEY must be set", "config");
    }
    this.creds = { login, password, apikey: apiKey };
    this.fetch = fetchImpl;
    this.now = now;
    this.token = null;
    this.tokenExpiresAt = 0;
    this.serverVersion = null;
    this.pendingAuth = null;
  }

  static fromEnv(env = process.env, options = {}) {
    return new TeamPassClient({
      url: env.TEAMPASS_URL,
      login: env.TEAMPASS_LOGIN,
      password: env.TEAMPASS_PASSWORD,
      apiKey: env.TEAMPASS_APIKEY,
      allowHttp: env.TEAMPASS_ALLOW_HTTP === "1",
      ...options,
    });
  }

  secrets() {
    return [this.creds.password, this.creds.apikey, this.creds.login, this.token];
  }

  tokenValid() {
    return Boolean(this.token) && this.now() < this.tokenExpiresAt - RENEW_MARGIN_MS;
  }

  async authorize() {
    if (!this.pendingAuth) {
      this.pendingAuth = this.#authorize().finally(() => {
        this.pendingAuth = null;
      });
    }
    return this.pendingAuth;
  }

  async #authorize() {
    this.token = null;
    const res = await this.#send("POST", "authorize", { body: this.creds });
    const data = await this.#parse(res);
    if (!res.ok || !data || typeof data.token !== "string") {
      throw this.#error(res.status, data, "authorize");
    }
    this.token = data.token;
    // Without an exp claim, fall back to the server's default duration (60 min).
    this.tokenExpiresAt = jwtExpiryMs(data.token) ?? this.now() + 60 * 60_000;
    this.serverVersion = data.teampass_version ?? null;
  }

  /** Calls an API route such as "folder/listFolders"; renews the JWT when needed. */
  async request(method, route, { query, body, headers } = {}) {
    if (!this.tokenValid()) await this.authorize();
    let res = await this.#send(method, route, { query, body, headers, auth: true });
    if (res.status === 401) {
      await this.authorize();
      res = await this.#send(method, route, { query, body, headers, auth: true });
    }
    const data = await this.#parse(res);
    if (!res.ok) throw this.#error(res.status, data, route);
    if (data && typeof data === "object" && !Array.isArray(data) && data.error === true) {
      throw this.#error(res.status, data, route);
    }
    return data;
  }

  async #send(method, route, { query, body, headers = {}, auth = false }) {
    const url = new URL(`${this.base}/${route}`);
    for (const [k, v] of Object.entries(query ?? {})) {
      if (v !== undefined && v !== null && v !== "") url.searchParams.set(k, String(v));
    }
    const h = { Accept: "application/json", ...headers };
    if (body !== undefined) h["Content-Type"] = "application/json";
    if (auth) h.Authorization = `Bearer ${this.token}`;
    try {
      return await this.fetch(url, {
        method,
        headers: h,
        body: body === undefined ? undefined : JSON.stringify(body),
        redirect: "error",
      });
    } catch (err) {
      throw new TeamPassError(0, `cannot reach TeamPass: ${scrub(err?.cause?.code ?? err?.message, this.secrets())}`, "network");
    }
  }

  async #parse(res) {
    const text = await res.text();
    if (!text) return null;
    try {
      return JSON.parse(text);
    } catch {
      return { message: text };
    }
  }

  #error(status, data, route) {
    const detail = data && typeof data === "object" ? data.error_message ?? data.message ?? data.error : data;
    const parts = [`${route}: HTTP ${status}`];
    if (STATUS_HINTS[status]) parts.push(STATUS_HINTS[status]);
    if (typeof detail === "string" && detail) {
      parts.push(scrub(detail, this.secrets()).slice(0, MAX_ERROR_TEXT));
    }
    return new TeamPassError(status, parts.join(" — "));
  }
}
