// MCP server definition: registers the TeamPass tools with their input schemas.

import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { z } from "zod";
import { TeamPassError } from "./client.js";
import { createTools } from "./tools.js";

export const VERSION = "0.1.0";

const ok = (data) => ({ content: [{ type: "text", text: JSON.stringify(data, null, 2) }] });

const fail = (err, secrets) => {
  const msg = err instanceof TeamPassError ? err.message : "unexpected error";
  let text = msg;
  for (const s of secrets()) if (typeof s === "string" && s.length >= 4) text = text.split(s).join("***");
  return { isError: true, content: [{ type: "text", text }] };
};

const itemFields = {
  label: z.string().min(1).optional(),
  password: z.string().optional(),
  login: z.string().optional(),
  email: z.string().optional(),
  url: z.string().optional(),
  description: z.string().optional(),
  tags: z.string().optional().describe("Space-separated tags"),
  icon: z.string().optional(),
  totp: z.string().optional().describe("Base32 secret or otpauth:// URI"),
  anyone_can_modify: z.boolean().optional(),
};

export function buildServer(client, settings) {
  const tools = createTools(client, settings);
  const server = new McpServer({ name: "teampass", version: VERSION });
  const run = (name) => async (args) => {
    try {
      return ok(await tools[name](args ?? {}));
    } catch (err) {
      return fail(err, () => client.secrets());
    }
  };
  const readOnly = { readOnlyHint: true, openWorldHint: true };
  const writes = { readOnlyHint: false, destructiveHint: false, openWorldHint: true };

  server.registerTool(
    "list_folders",
    {
      title: "List folders",
      description: "List the folders the API user can access, flattened with their path.",
      inputSchema: {},
      annotations: readOnly,
    },
    run("list_folders"),
  );

  server.registerTool(
    "list_items",
    {
      title: "List items in folders",
      description: "List items of the given folders (not recursive). Never returns passwords.",
      inputSchema: {
        folder_ids: z.array(z.number().int().positive()).min(1),
        limit: z.number().int().min(1).max(500).optional(),
        offset: z.number().int().min(0).optional(),
      },
      annotations: readOnly,
    },
    run("list_items"),
  );

  server.registerTool(
    "find_items",
    {
      title: "Find items",
      description: "Find items by label (substring) or by URL. Never returns passwords.",
      inputSchema: {
        label: z.string().min(1).optional(),
        url: z.string().min(1).optional(),
        limit: z.number().int().min(1).max(500).optional(),
      },
      annotations: readOnly,
    },
    run("find_items"),
  );

  server.registerTool(
    "get_item",
    {
      title: "Get item",
      description: settings.reveal
        ? "Get one item, including its password in the `password` field."
        : "Get one item's details. The password is not returned (reveal is disabled on this server).",
      inputSchema: { id: z.number().int().positive() },
      annotations: readOnly,
    },
    run("get_item"),
  );

  server.registerTool(
    "create_item",
    {
      title: "Create item",
      description: "Create an item in a folder. Requires TEAMPASS_MCP_WRITE=1.",
      inputSchema: {
        ...itemFields,
        label: z.string().min(1),
        folder_id: z.number().int().positive(),
        idempotency_key: z.string().min(1).max(128).optional(),
      },
      annotations: writes,
    },
    run("create_item"),
  );

  server.registerTool(
    "update_item",
    {
      title: "Update item",
      description: "Update fields of an existing item; omitted fields are kept. Requires TEAMPASS_MCP_WRITE=1.",
      inputSchema: {
        id: z.number().int().positive(),
        ...itemFields,
        folder_id: z.number().int().positive().optional(),
        revision: z.number().int().optional().describe("Refuse the update if the item changed since this revision"),
      },
      annotations: writes,
    },
    run("update_item"),
  );

  server.registerTool(
    "create_folder",
    {
      title: "Create folder",
      description: "Create a folder under parent_id (0 = root). Requires TEAMPASS_MCP_WRITE=1 and folder-creation rights.",
      inputSchema: {
        title: z.string().min(1),
        parent_id: z.number().int().min(0),
        complexity: z.number().int().optional().describe("Minimum password strength: 0, 20, 38, 48 or 60"),
      },
      annotations: writes,
    },
    run("create_folder"),
  );

  return server;
}
