import test from "node:test";
import assert from "node:assert/strict";
import { TeamPassClient, TeamPassError, apiBaseUrl, jwtExpiryMs } from "../src/client.js";
import { CREDS, startFake } from "./fake-teampass.js";

const make = (url, extra = {}) =>
  new TeamPassClient({ url, login: CREDS.login, password: CREDS.password, apiKey: CREDS.apikey, allowHttp: true, ...extra });

test("apiBaseUrl points at the API entry point and requires https", () => {
  assert.equal(apiBaseUrl("https://vault.example.com"), "https://vault.example.com/api/index.php");
  assert.equal(apiBaseUrl("https://vault.example.com/tp/"), "https://vault.example.com/tp/api/index.php");
  assert.equal(apiBaseUrl("https://vault.example.com/api/index.php"), "https://vault.example.com/api/index.php");
  assert.throws(() => apiBaseUrl("http://vault.example.com"), /https/);
  assert.equal(apiBaseUrl("http://127.0.0.1:8080", { allowHttp: true }), "http://127.0.0.1:8080/api/index.php");
  assert.throws(() => apiBaseUrl(""), /TEAMPASS_URL/);
});

test("fromEnv refuses missing credentials", () => {
  assert.throws(() => TeamPassClient.fromEnv({ TEAMPASS_URL: "https://vault.example.com" }), /TEAMPASS_LOGIN/);
});

test("authenticates once with login, password and API key, then sends the bearer token", async (t) => {
  const fake = await startFake({ routes: { "GET folder/listFolders": () => [200, []] } });
  t.after(fake.close);
  const client = make(fake.url);
  await client.request("GET", "folder/listFolders");
  await client.request("GET", "folder/listFolders");
  assert.equal(fake.state.authCount, 1);
  const auth = fake.state.calls[0];
  assert.equal(auth.route, "authorize");
  assert.deepEqual(auth.body, { login: CREDS.login, password: CREDS.password, apikey: CREDS.apikey });
  assert.match(fake.state.calls[1].headers.authorization, /^Bearer eyJ/);
  assert.equal(client.serverVersion, "3.2.5.1");
});

test("renews the token before it expires", async (t) => {
  const fake = await startFake({ tokenTtlSeconds: 3600, routes: { "GET folder/listFolders": () => [200, []] } });
  t.after(fake.close);
  let now = Date.now();
  const client = make(fake.url, { now: () => now });
  await client.request("GET", "folder/listFolders");
  now += 3600_000 - 30_000; // inside the renewal margin
  await client.request("GET", "folder/listFolders");
  assert.equal(fake.state.authCount, 2);
});

test("re-authenticates once after a 401 and retries the call", async (t) => {
  const fake = await startFake({ routes: { "GET folder/listFolders": () => [200, [{ id: 1, title: "A" }]] } });
  t.after(fake.close);
  const client = make(fake.url);
  await client.request("GET", "folder/listFolders");
  fake.state.revokeAll = true;
  const rows = await client.request("GET", "folder/listFolders");
  assert.equal(rows[0].title, "A");
  assert.equal(fake.state.authCount, 2);
});

test("errors never contain the credentials or the token", async (t) => {
  const fake = await startFake({
    routes: { "GET item/get": ({ headers }) => [500, { error: `boom ${CREDS.password} ${CREDS.apikey} ${headers.authorization}` }] },
  });
  t.after(fake.close);
  const client = make(fake.url);
  const err = await client.request("GET", "item/get", { query: { id: 1 } }).catch((e) => e);
  assert.ok(err instanceof TeamPassError);
  assert.equal(err.status, 500);
  for (const s of [CREDS.password, CREDS.apikey, client.token]) assert.ok(!err.message.includes(s), err.message);
  assert.doesNotMatch(err.message, /eyJ/);

  const bad = new TeamPassClient({ url: fake.url, login: CREDS.login, password: "wrong-password-x", apiKey: CREDS.apikey, allowHttp: true });
  const authErr = await bad.request("GET", "folder/listFolders").catch((e) => e);
  assert.equal(authErr.status, 401);
  assert.ok(!authErr.message.includes("wrong-password-x"), authErr.message);
  assert.match(authErr.message, /authentication refused/);
});

test("jwtExpiryMs reads the exp claim", () => {
  const tok = `x.${Buffer.from(JSON.stringify({ exp: 100 })).toString("base64url")}.y`;
  assert.equal(jwtExpiryMs(tok), 100_000);
  assert.equal(jwtExpiryMs("garbage"), null);
});
