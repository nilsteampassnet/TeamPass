import test from "node:test";
import assert from "node:assert/strict";
import { TeamPassClient } from "../src/client.js";
import { createTools, settingsFromEnv } from "../src/tools.js";
import { CREDS, startFake } from "./fake-teampass.js";

const SECRET = "Item-Password-Do-Not-Leak";
const ITEM = {
  id: 7, label: "Router", description: "edge router", pwd: SECRET, url: "https://router.example.com",
  login: "admin", email: "", id_tree: 3, folder_label: "Network", path: "Infra / Network",
  totp: "JBSWY3DPEHPK3PXP", tags: "net", revision: 4,
  fields: [{ id: 1, title: "PIN", type: "text", masked: 1, value: "4321" }, { id: 2, title: "Site", type: "text", masked: 0, value: "HQ" }],
};

async function setup(t, routes, env = {}) {
  const fake = await startFake({ routes });
  t.after(fake.close);
  const client = new TeamPassClient({ url: fake.url, login: CREDS.login, password: CREDS.password, apiKey: CREDS.apikey, allowHttp: true });
  return { fake, tools: createTools(client, settingsFromEnv(env)) };
}

test("defaults are read-only and without reveal", () => {
  assert.deepEqual(settingsFromEnv({}), { write: false, reveal: false });
  assert.deepEqual(settingsFromEnv({ TEAMPASS_MCP_WRITE: "1", TEAMPASS_MCP_REVEAL: "1" }), { write: true, reveal: true });
});

test("list_folders flattens the tree with paths", async (t) => {
  const { tools } = await setup(t, {
    "GET folder/listFolders": () => [200, [{ id: 1, title: "Infra", complexity: 0, childrens: [{ id: 3, title: "Network", complexity: 38, childrens: [] }] }]],
  });
  assert.deepEqual(await tools.list_folders(), [
    { id: 1, title: "Infra", parent_id: null, path: "Infra", complexity: 0 },
    { id: 3, title: "Network", parent_id: 1, path: "Infra / Network", complexity: 38 },
  ]);
});

test("list_items falls back to item/inFolders on older servers and never returns secrets", async (t) => {
  const { tools, fake } = await setup(t, { "GET item/inFolders": () => [200, [ITEM]] });
  const rows = await tools.list_items({ folder_ids: [3, 3] });
  assert.equal(fake.state.calls.find((c) => c.route === "item/inFolders").query.folders, "3");
  assert.deepEqual(rows, [{ id: 7, label: "Router", login: "admin", url: "https://router.example.com", folder_id: 3, folder_label: "Network", path: "Infra / Network", tags: "net", revision: 4, has_otp: true }]);
  const text = JSON.stringify(rows);
  for (const s of [SECRET, "JBSWY3DPEHPK3PXP", "4321"]) assert.ok(!text.includes(s));
});

test("list_items uses item/summaries when available", async (t) => {
  const { tools, fake } = await setup(t, { "GET item/summaries": () => [200, [{ id: 7, folder_id: 3, label: "Router", revision: 4 }]] });
  assert.deepEqual(await tools.list_items({ folder_ids: [3] }), [{ id: 7, label: "Router", folder_id: 3, revision: 4 }]);
  assert.ok(!fake.state.calls.some((c) => c.route === "item/inFolders"));
  await assert.rejects(tools.list_items({ folder_ids: [] }), /folder_ids/);
});

test("find_items by label and by url strips secrets", async (t) => {
  const { tools } = await setup(t, {
    "GET item/get": ({ query }) => [200, query.like === "1" ? [ITEM] : []],
    "GET item/findByUrl": () => [200, [{ id: 7, label: "Router", login: "admin", url: ITEM.url, folder_id: 3, has_otp: true }]],
  });
  const byLabel = await tools.find_items({ label: "rout" });
  assert.equal(byLabel[0].id, 7);
  assert.ok(!JSON.stringify(byLabel).includes(SECRET));
  const byUrl = await tools.find_items({ url: "router.example.com", label: "nomatch" });
  assert.deepEqual(byUrl, []);
  await assert.rejects(tools.find_items({}), /label or url/);
});

test("get_item hides the password, OTP secret and masked fields unless reveal is on", async (t) => {
  const routes = { "GET item/get": () => [200, [ITEM]] };
  const hidden = await (await setup(t, routes)).tools.get_item({ id: 7 });
  assert.equal(hidden.password, undefined);
  assert.equal(hidden.has_password, true);
  assert.equal(hidden.has_otp, true);
  assert.deepEqual(hidden.fields[0], { id: 1, title: "PIN", type: "text", masked: 1, value_hidden: true });
  assert.equal(hidden.fields[1].value, "HQ");
  assert.ok(!JSON.stringify(hidden).includes(SECRET));
  assert.ok(!JSON.stringify(hidden).includes("JBSWY3DPEHPK3PXP"));

  const shown = await (await setup(t, routes, { TEAMPASS_MCP_REVEAL: "1" })).tools.get_item({ id: 7 });
  assert.equal(shown.password, SECRET);
  assert.equal(shown.totp, "JBSWY3DPEHPK3PXP");
  assert.equal(shown.fields[0].value, "4321");
});

test("get_item reports a missing item", async (t) => {
  const { tools } = await setup(t, { "GET item/get": () => [200, []] });
  await assert.rejects(tools.get_item({ id: 99 }), /not found/);
});

test("writes are refused by default without calling the server", async (t) => {
  const { tools, fake } = await setup(t, {});
  await assert.rejects(tools.create_item({ label: "x", folder_id: 3 }), /TEAMPASS_MCP_WRITE=1/);
  await assert.rejects(tools.update_item({ id: 7, label: "y" }), /read-only/);
  await assert.rejects(tools.create_folder({ title: "z", parent_id: 1 }), /read-only/);
  assert.equal(fake.state.calls.length, 0);
});

test("create_item and update_item send the API's fields when writes are on", async (t) => {
  const { tools, fake } = await setup(t, {
    "POST item/create": ({ body, headers }) => [201, { error: false, newId: 42, revision: 1, echo: body, key: headers["idempotency-key"] }],
    "PUT item/update": ({ body }) => [200, { error: false, item_id: body.id, revision: 5 }],
  }, { TEAMPASS_MCP_WRITE: "1" });
  assert.deepEqual(await tools.create_item({ label: "New", folder_id: 3, password: "pw-1234" }), { id: 42, revision: 1 });
  const create = fake.state.calls.find((c) => c.route === "item/create");
  assert.deepEqual(create.body, { label: "New", folder_id: 3, password: "pw-1234", login: "", email: "", url: "", tags: "", anyone_can_modify: 0 });
  assert.ok(create.headers["idempotency-key"]);

  assert.deepEqual(await tools.update_item({ id: 7, login: "root", revision: 4 }), { id: 7, revision: 5 });
  assert.deepEqual(fake.state.calls.find((c) => c.route === "item/update").body, { id: 7, login: "root", revision: 4 });
  await assert.rejects(tools.update_item({ id: 7 }), /nothing to update/);
});

test("create_folder explains a 403 from the server", async (t) => {
  const { tools } = await setup(t, { "POST folder/create": () => [403, { error: "Access forbidden" }] }, { TEAMPASS_MCP_WRITE: "1" });
  const err = await tools.create_folder({ title: "Client A", parent_id: 10 }).catch((e) => e);
  assert.equal(err.status, 403);
  assert.match(err.message, /not allowed to create folders/);
});
