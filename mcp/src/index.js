#!/usr/bin/env node
// Entry point: TeamPass MCP server over stdio. Configuration comes from the
// environment only; nothing is written to stdout except the MCP protocol.

import { StdioServerTransport } from "@modelcontextprotocol/sdk/server/stdio.js";
import { TeamPassClient } from "./client.js";
import { buildServer } from "./server.js";
import { settingsFromEnv } from "./tools.js";

let client;
try {
  client = TeamPassClient.fromEnv();
} catch (err) {
  process.stderr.write(`teampass-mcp: ${err.message}\n`);
  process.exit(1);
}

const server = buildServer(client, settingsFromEnv());
await server.connect(new StdioServerTransport());
