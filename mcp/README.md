# TeamPass MCP server

A [Model Context Protocol](https://modelcontextprotocol.io) server that lets AI agents and
MCP clients use a TeamPass vault through its REST API (`/api/index.php`), instead of
hand-written `curl` calls.

It runs over stdio, authenticates with the API user's login, password and API key, keeps the
short-lived JWT in memory and renews it automatically (before it expires, or once after a 401).

## Safe by default

| Setting | Default | Effect |
|---|---|---|
| `TEAMPASS_MCP_REVEAL=1` | off | `get_item` returns the password (field `password`), the TOTP secret and masked custom fields. Without it, they are never returned: the item only says `has_password` / `has_otp`. |
| `TEAMPASS_MCP_WRITE=1` | off | Enables `create_item`, `update_item` and `create_folder`. Without it, they are refused before any request is sent. |

Listings (`list_items`, `find_items`) are built from an allow-list of fields and never carry a
secret, whatever the settings. Error messages never include the credentials or the token, and the
server writes nothing to stdout except the MCP protocol.

## Tools

| Tool | Description |
|---|---|
| `list_folders` | Folders readable by the API user, flattened with `id`, `parent_id` and `path`. |
| `list_items(folder_ids, limit?, offset?)` | Items of the given folders (not recursive), without secrets. |
| `find_items(label? , url?)` | Items whose label contains the text, or whose URL matches. No secrets. |
| `get_item(id)` | One item's details; the password only with `TEAMPASS_MCP_REVEAL=1`. |
| `create_item(label, folder_id, …)` | Creates an item (write mode). |
| `update_item(id, …, revision?)` | Updates the given fields only; `revision` refuses the update if the item changed meanwhile (write mode). |
| `create_folder(title, parent_id, complexity?)` | Creates a folder (write mode). A 403 means the API user's role may not create folders there. |

On TeamPass versions without `item/summaries`, `list_items` and `find_items` fall back to
`item/inFolders` and `item/get`, still returning only the allowed fields.

## Configuration

| Variable | Required | Description |
|---|---|---|
| `TEAMPASS_URL` | yes | Instance URL, e.g. `https://vault.example.com` (the `/api/index.php` suffix is optional). HTTPS only. |
| `TEAMPASS_LOGIN` | yes | API user login. |
| `TEAMPASS_PASSWORD` | yes | API user password. |
| `TEAMPASS_APIKEY` | yes | API key of that user. |
| `TEAMPASS_ALLOW_HTTP` | no | `1` allows a plain `http://` URL (local testing only; TeamPass itself refuses credentials over HTTP). |

The API must be enabled in TeamPass (Administration → API) and the user needs an API key.
Use a dedicated, non-administrator user: TeamPass refuses item operations to administrators.

### Example (Claude Code / any MCP client)

```json
{
  "mcpServers": {
    "teampass": {
      "command": "node",
      "args": ["/path/to/TeamPass/mcp/src/index.js"],
      "env": {
        "TEAMPASS_URL": "https://vault.example.com",
        "TEAMPASS_LOGIN": "api-agent",
        "TEAMPASS_PASSWORD": "<from your secret store>",
        "TEAMPASS_APIKEY": "<from your secret store>"
      }
    }
  }
}
```

Run `npm ci` in `mcp/` once before starting it.

## Development

Node.js 20 or newer.

```bash
cd mcp
npm ci
npm test
```

The tests run against a local fake of the TeamPass API (`test/fake-teampass.js`) and cover
authentication, token renewal, secret-free listings, and the write and reveal gates. The `mcp/`
directory is a repository artifact: it is not part of the PHP application or its file-integrity
manifest.
