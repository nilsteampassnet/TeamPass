// End-to-end over the MCP protocol with an in-memory transport.
import test from "node:test";
import assert from "node:assert/strict";
import { Client } from "@modelcontextprotocol/sdk/client/index.js";
import { InMemoryTransport } from "@modelcontextprotocol/sdk/inMemory.js";
import { TeamPassClient } from "../src/client.js";
import { buildServer } from "../src/server.js";
import { CREDS, startFake } from "./fake-teampass.js";

async function connect(t, routes, settings) {
  const fake = await startFake({ routes });
  t.after(fake.close);
  const tp = new TeamPassClient({ url: fake.url, login: CREDS.login, password: CREDS.password, apiKey: CREDS.apikey, allowHttp: true });
  const server = buildServer(tp, settings);
  const [a, b] = InMemoryTransport.createLinkedPair();
  const client = new Client({ name: "test", version: "0" });
  await Promise.all([server.connect(a), client.connect(b)]);
  t.after(() => client.close());
  return { client, fake };
}

test("exposes the seven tools", async (t) => {
  const { client } = await connect(t, {}, { write: false, reveal: false });
  const { tools } = await client.listTools();
  assert.deepEqual(tools.map((x) => x.name).sort(), [
    "create_folder", "create_item", "find_items", "get_item", "list_folders", "list_items", "update_item",
  ]);
});

test("a tool call returns JSON text; a refused write is an error result", async (t) => {
  const { client } = await connect(t, { "GET item/get": () => [200, [{ id: 7, label: "Router", pwd: "hidden-pw-123" }]] }, { write: false, reveal: false });
  const res = await client.callTool({ name: "get_item", arguments: { id: 7 } });
  assert.ok(!res.isError);
  const item = JSON.parse(res.content[0].text);
  assert.equal(item.label, "Router");
  assert.ok(!res.content[0].text.includes("hidden-pw-123"));

  const denied = await client.callTool({ name: "create_item", arguments: { label: "x", folder_id: 1 } });
  assert.equal(denied.isError, true);
  assert.match(denied.content[0].text, /read-only/);
});

test("server errors come back without credentials", async (t) => {
  const { client } = await connect(t, { "GET folder/listFolders": () => [500, { error: `db down for ${CREDS.password}` }] }, { write: false, reveal: false });
  const res = await client.callTool({ name: "list_folders", arguments: {} });
  assert.equal(res.isError, true);
  assert.ok(!res.content[0].text.includes(CREDS.password));
  assert.match(res.content[0].text, /HTTP 500/);
});
