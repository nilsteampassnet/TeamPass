// Tool implementations, independent of the MCP transport so they can be tested
// directly. Listings never carry secret values: they are built from an
// allow-list of fields. get_item returns the password only when reveal is on.

import { randomUUID } from "node:crypto";
import { TeamPassError } from "./client.js";

const LIST_FIELDS = ["id", "label", "login", "url", "folder_id", "folder_label", "path", "tags", "revision"];
const MAX_LIMIT = 500;

export function settingsFromEnv(env = process.env) {
  return {
    write: env.TEAMPASS_MCP_WRITE === "1",
    reveal: env.TEAMPASS_MCP_REVEAL === "1",
  };
}

/** Keeps only non-secret fields of an item returned by any listing route. */
export function listEntry(item) {
  const src = { ...item };
  if (src.folder_id === undefined && src.id_tree !== undefined) src.folder_id = src.id_tree;
  const out = {};
  for (const k of LIST_FIELDS) {
    if (src[k] !== undefined && src[k] !== null && src[k] !== "") out[k] = src[k];
  }
  if (out.id !== undefined) out.id = Number(out.id);
  if (out.folder_id !== undefined) out.folder_id = Number(out.folder_id);
  if (item.has_otp !== undefined || item.totp !== undefined) out.has_otp = Boolean(item.has_otp ?? item.totp);
  return out;
}

/** Item detail: the password and OTP secret only with reveal; masked custom fields likewise. */
export function itemDetail(item, { reveal }) {
  const { pwd, password, totp, fields, ...rest } = item;
  const out = { ...rest, has_password: Boolean(pwd ?? password), has_otp: Boolean(totp) };
  if (Array.isArray(fields)) {
    out.fields = fields.map((f) => {
      const { value, ...meta } = f;
      return reveal || !Number(f.masked) ? { ...meta, value } : { ...meta, value_hidden: true };
    });
  }
  if (reveal) {
    out.password = pwd ?? password ?? "";
    if (totp) out.totp = totp;
  }
  return out;
}

/** Flattens the nested folder tree into rows with their path. */
export function flattenFolders(nodes, parent = null, prefix = []) {
  const rows = [];
  for (const n of nodes ?? []) {
    const path = [...prefix, n.title];
    rows.push({
      id: Number(n.id),
      title: n.title,
      parent_id: parent,
      path: path.join(" / "),
      complexity: n.complexity ?? 0,
      ...(n.isVisible === false ? { visible: false } : {}),
    });
    rows.push(...flattenFolders(n.childrens, Number(n.id), path));
  }
  return rows;
}

function parseIds(ids) {
  const list = (Array.isArray(ids) ? ids : String(ids ?? "").split(","))
    .map((v) => Number(String(v).trim()))
    .filter((v) => Number.isInteger(v) && v > 0);
  if (list.length === 0) throw new TeamPassError(400, "folder_ids must contain at least one positive folder id", "input");
  return [...new Set(list)];
}

function clampLimit(limit, fallback = 100) {
  const n = Number(limit ?? fallback);
  return Math.min(Math.max(Number.isFinite(n) ? Math.trunc(n) : fallback, 1), MAX_LIMIT);
}

function requireWrite(settings, tool) {
  if (!settings.write) {
    throw new TeamPassError(
      0,
      `${tool} is disabled: this server is read-only. Set TEAMPASS_MCP_WRITE=1 to allow creating and updating.`,
      "write_disabled",
    );
  }
}

/** True when the server does not know the route (older TeamPass versions). */
function routeMissing(err) {
  return err instanceof TeamPassError && (err.status === 404 || err.status === 405 || err.status === 400);
}

const ITEM_WRITE_KEYS = ["label", "password", "description", "login", "email", "url", "tags", "folder_id", "icon", "anyone_can_modify", "totp"];

function pick(obj, keys) {
  const out = {};
  for (const k of keys) if (obj[k] !== undefined) out[k] = obj[k];
  return out;
}

export function createTools(client, settings) {
  return {
    async list_folders() {
      const tree = await client.request("GET", "folder/listFolders", { query: { limit: MAX_LIMIT } });
      return flattenFolders(Array.isArray(tree) ? tree : []);
    },

    async list_items({ folder_ids, limit, offset }) {
      const folders = parseIds(folder_ids).join(",");
      const query = { folders, limit: clampLimit(limit), offset: offset ?? 0 };
      let rows;
      try {
        rows = await client.request("GET", "item/summaries", { query });
      } catch (err) {
        if (!routeMissing(err)) throw err;
        rows = await client.request("GET", "item/inFolders", { query });
      }
      return (Array.isArray(rows) ? rows : []).map(listEntry);
    },

    async find_items({ label, url, limit }) {
      if (!label && !url) throw new TeamPassError(400, "give label or url", "input");
      let rows;
      if (url) {
        rows = await client.request("GET", "item/findByUrl", { query: { url } });
        if (label) {
          const needle = label.toLowerCase();
          rows = (rows ?? []).filter((r) => String(r.label ?? "").toLowerCase().includes(needle));
        }
      } else {
        const lim = clampLimit(limit, 50);
        try {
          rows = await client.request("GET", "item/summaries", { query: { label, limit: lim } });
        } catch (err) {
          if (!routeMissing(err)) throw err;
          rows = await client.request("GET", "item/get", { query: { label, like: 1, limit: lim } });
        }
      }
      return (Array.isArray(rows) ? rows : []).map(listEntry);
    },

    async get_item({ id }) {
      const rows = await client.request("GET", "item/get", { query: { id } });
      const item = Array.isArray(rows) ? rows[0] : rows;
      if (!item) throw new TeamPassError(404, `item ${id} not found or not readable by the API user`, "not_found");
      return itemDetail(item, settings);
    },

    async create_item(input) {
      requireWrite(settings, "create_item");
      const body = {
        label: input.label,
        folder_id: input.folder_id,
        password: input.password ?? "",
        login: input.login ?? "",
        email: input.email ?? "",
        url: input.url ?? "",
        tags: input.tags ?? "",
        anyone_can_modify: input.anyone_can_modify ? 1 : 0,
        ...pick(input, ["description", "icon", "totp"]),
      };
      const res = await client.request("POST", "item/create", {
        body,
        headers: { "Idempotency-Key": input.idempotency_key ?? randomUUID() },
      });
      return { id: Number(res?.newId ?? res?.item_id), revision: res?.revision ?? null };
    },

    async update_item(input) {
      requireWrite(settings, "update_item");
      const body = { id: input.id, ...pick(input, ITEM_WRITE_KEYS) };
      if (body.anyone_can_modify !== undefined) body.anyone_can_modify = body.anyone_can_modify ? 1 : 0;
      if (input.revision !== undefined) body.revision = input.revision;
      if (Object.keys(body).length === 1) throw new TeamPassError(400, "nothing to update", "input");
      const res = await client.request("PUT", "item/update", { body });
      return { id: Number(res?.item_id ?? input.id), revision: res?.revision ?? null };
    },

    async create_folder(input) {
      requireWrite(settings, "create_folder");
      const body = { title: input.title, parent_id: input.parent_id, complexity: input.complexity ?? 0 };
      try {
        const res = await client.request("POST", "folder/create", { body });
        return { id: Number(res?.newId), title: input.title, parent_id: input.parent_id };
      } catch (err) {
        if (err instanceof TeamPassError && err.status === 403) {
          throw new TeamPassError(
            403,
            "folder/create: HTTP 403 — the API user is not allowed to create folders here. " +
              "Ask an administrator to grant folder creation on the parent folder (or root) to this user's role.",
            "forbidden",
          );
        }
        throw err;
      }
    },
  };
}
