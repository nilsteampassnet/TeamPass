// A tiny stand-in for the TeamPass REST API, enough for the client and tools tests.
import http from "node:http";

export const CREDS = { login: "api-user", password: "s3cret-pass-value", apikey: "KEY-0123456789abcdef" };

function jwt(expSeconds, n) {
  const enc = (o) => Buffer.from(JSON.stringify(o)).toString("base64url");
  return `${enc({ alg: "HS256", typ: "JWT" })}.${enc({ exp: expSeconds, n })}.sig${n}`;
}

export async function startFake({ tokenTtlSeconds = 3600, routes = {} } = {}) {
  const state = { authCount: 0, calls: [], validTokens: new Set(), revokeAll: false };
  const server = http.createServer(async (req, res) => {
    const url = new URL(req.url, "http://x");
    const route = url.pathname.replace(/^\/api\/index\.php\//, "");
    let body = "";
    for await (const chunk of req) body += chunk;
    const json = body ? JSON.parse(body) : undefined;
    const send = (status, data) => {
      res.writeHead(status, { "Content-Type": "application/json" });
      res.end(data === undefined ? "" : JSON.stringify(data));
    };
    state.calls.push({ method: req.method, route, query: Object.fromEntries(url.searchParams), body: json, headers: req.headers });

    if (route === "authorize") {
      if (json?.login !== CREDS.login || json?.password !== CREDS.password || json?.apikey !== CREDS.apikey) {
        return send(401, { error: `Login failed for ${json?.login} with password ${json?.password}` });
      }
      state.authCount += 1;
      const token = jwt(Math.floor(Date.now() / 1000) + tokenTtlSeconds, state.authCount);
      state.validTokens.add(token);
      return send(200, { token, teampass_version: "3.2.5.1", teampass_version_major: "3.2.5", teampass_version_minor: "1" });
    }
    const token = String(req.headers.authorization ?? "").replace(/^Bearer /, "");
    if (!state.validTokens.has(token) || state.revokeAll) {
      state.revokeAll = false;
      state.validTokens.clear();
      return send(401, { error: "Invalid or expired token" });
    }
    const handler = routes[`${req.method} ${route}`];
    if (!handler) return send(404, { error: "Unknown action" });
    const [status, data] = await handler({ query: Object.fromEntries(url.searchParams), body: json, headers: req.headers });
    return send(status, data);
  });
  await new Promise((r) => server.listen(0, "127.0.0.1", r));
  const { port } = server.address();
  return {
    url: `http://127.0.0.1:${port}`,
    state,
    close: () => new Promise((r) => server.close(r)),
  };
}
