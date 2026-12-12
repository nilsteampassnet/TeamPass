<!-- docs/features/rights.md -->

## Overview

> 🔔 **Administrator ≠ access to items.** The Administrator privilege in Teampass is a purely administrative role: it grants access to configuration pages (users, roles, folders, settings, logs) but **not** to folder contents or items. Item access is always and exclusively controlled through roles or direct folder grants, for every account without exception.

In Teampass, access to items is controlled at the **folder** level through a layered system:

```
User account
  ├── Roles  (one or more)
  │     └── Folder permissions  (one permission type per folder per role)
  │               └── Effective access  (resolved when the user has multiple roles)
  ├── Allowed folders  (direct grants — always full write, override role-based read-only)
  └── Forbidden folders  (explicit denials — override everything, including direct grants)
```

The three layers are evaluated in priority order:

> **Forbidden folders** (highest priority) › **Direct folder grants** › **Role-based permissions** (lowest priority)

---

## Direct folder grants and forbidden folders

In addition to role-based permissions, an administrator can assign **per-user folder overrides** directly on a user account. These operate independently of roles and take priority over them.

### Allowed folders (direct grants)

An administrator can designate specific folders as **explicitly allowed** for a given user (configured in the Users page, "Folder rights" section).

- The access granted is always **full write (`W`)**, regardless of what any role would give.
- If a role would otherwise restrict that folder to read-only, the direct grant wins and the user gets write access.
- These folders are visible in the "Visible folders" diagnostic modal with a **"Specific"** badge (no role badge) to distinguish them from role-based entries.

> 💡 Use direct grants when a user needs elevated access to one specific folder without changing their roles or creating a dedicated role for the exception.

### Forbidden folders (explicit denials)

An administrator can also designate specific folders as **explicitly forbidden** for a given user.

- A forbidden folder is **completely invisible** to that user — no access whatsoever.
- Forbidden folders override **everything**: role-based permissions and direct grants alike.
- Even if a role grants write access to a folder, adding it to the forbidden list removes all access.

> 🔔 Forbidden folders are the strongest override in the system. They are useful for blocking access to sensitive folders without having to restructure roles.

### Priority summary

| Source | Effective access | Can be overridden by |
|--------|-----------------|---------------------|
| Role-based permission | `W`, `ND`, `NE`, `NDNE`, or `R` | Direct grant (upgrades R→W), forbidden folder (removes all) |
| Direct grant (allowed folder) | Always `W` | Forbidden folder only |
| Forbidden folder | No access | Nothing — highest priority |

### Storage

| Layer | Database table | Column |
|-------|---------------|--------|
| Allowed folders | `teampass_users_groups` | `group_id` (= folder ID) |
| Forbidden folders | `teampass_users_groups_forbidden` | `group_id` (= folder ID) |

---

## Permission types

Each role defines one permission type per folder it covers:

| Type | Label | Create item | Edit item | Delete item |
|------|-------|:-----------:|:---------:|:-----------:|
| `W`    | Write              | ✅ | ✅ | ✅ |
| `ND`   | Write, no delete   | ✅ | ✅ | ❌ |
| `NE`   | Write, no edit     | ✅ | ❌ | ✅ |
| `NDNE` | Write, no edit, no delete | ✅ | ❌ | ❌ |
| `R`    | Read only          | ❌ | ❌ | ❌ |

> 💡 "Create item" means the user can add new items inside the folder. "Edit" and "Delete" refer to existing items.

> 💡 **Moving an item** to another folder requires **Delete** on the folder it leaves and **Edit** on the folder it enters. A user with `ND` cannot move items out of a folder, and a user with `NE` or `NDNE` cannot move items into it. The rule is the same for the move action, the bulk move, the item edit form and the API.

---

## How roles and permissions combine

### Single role

When a user has exactly one role, their access to a folder is simply the permission type defined on that role for that folder. If the role has no entry for a given folder, the user has no access to it.

### Multiple roles — the resolution rule

A user can have several roles simultaneously (manually assigned by an administrator, or inherited from LDAP/AD groups — see [Authentication](authentication.md)).

When two or more roles define a permission on the **same folder**, Teampass combines them with the rule selected by the administrator in **Settings → Users → Permissions → Rights of users holding several roles**:

| Rule | What applies | Priority order |
|------|--------------|----------------|
| **Most restrictive right** (default) | The strictest permission type | `R` > `NDNE` > `NE` = `ND` > `W` |
| **Most permissive right** | The broadest permission type | `W` > `NE` = `ND` > `NDNE` > `R` |

**Special case — `ND` + `NE`:** if one role grants `ND` (no delete) and another grants `NE` (no edit) on the same folder, the result is `NDNE` (no edit, no delete), **with both rules**. They restrict different rights, so both restrictions apply.

A role that has **no entry** for the folder does not count: it neither grants nor restricts anything.

#### Examples

| Roles on folder X | Most restrictive (default) | Most permissive |
|-------------------|----------------------------|-----------------|
| `W` + `R`         | `R`                        | `W`             |
| `ND` + `R`        | `R`                        | `ND`            |
| `W` + `ND`        | `ND`                       | `W`             |
| `ND` + `NE`       | `NDNE`                     | `NDNE`          |
| `ND` + `NE` + `W` | `NDNE`                     | `W`             |
| `ND` + `NE` + `R` | `R`                        | `NDNE`          |
| `R` + `R`         | `R`                        | `R`             |

#### Choosing the rule

- **Most restrictive right** follows the least-privilege principle: a write role cannot override a more restrictive role on the same folder. To grant write access, **none** of the user's roles may define a more restrictive type (`R`, `NDNE`, `NE`, or `ND`) on that folder.
- **Most permissive right** suits organizations where a user holds a role in order to administer it. For example, a manager must hold the `Operators` role to manage it: with this rule, setting `Operators` to `R` on a folder does not limit the write access they get from their `Managers` role.

> 🔔 **With the most permissive rule, `R` no longer limits anything.** A role granting `W` cancels a read-only role on the same folder, and a role mapped from an LDAP/AD group can widen rights as well. Review the roles of your users before you enable it, and use [forbidden folders](#forbidden-folders-explicit-denials) when an access must be blocked whatever the roles say.

The rule applies in the same way to the web interface and the API. Changing it takes effect without signing users out: their folder tree is rebuilt. If Teampass runs on several servers, the other servers may need up to one minute.

The rule does not affect forbidden folders, direct grants, personal folders, item restrictions, read-only accounts, or the roles a manager may administer.

---

## Permission sources

A user's roles can come from two sources, which are merged together:

| Source | How it is assigned | Stored as |
|--------|-------------------|-----------|
| **Manual** | Administrator assigns a role directly to the user in the Users page | `source = 'manual'` in `teampass_users_roles` |
| **LDAP / AD groups** | At login, the user's AD group memberships are looked up and mapped to Teampass roles via the LDAP group mapping table | `source = 'ad'` in `teampass_users_roles` |

Both sources are combined before resolving effective permissions. The same [resolution rule](#multiple-roles--the-resolution-rule) applies regardless of source.

> 💡 LDAP group mapping is configured in **Settings → LDAP** and **Roles → LDAP synchronization**. See [Roles](roles.md) for setup instructions.

---

## Folder visibility

A user only sees folders they have at least one permission on — whether from a role, a direct grant, or both. Folders with no matching entry are invisible.

Forbidden folders are never shown, even if a role or direct grant would otherwise give access. They are completely absent from the user's folder tree.

The folder tree also reflects read-only status: folders where the effective permission is `R` are shown but the "Add item" button is hidden and item edit/delete actions are disabled.

---

## Diagnosing permissions for a user

An administrator can inspect the exact permissions a specific user has on every folder directly from the **Users** page:

1. Open **Users** in the administration menu.
2. Click the action menu next to a user and select **Visible folders**.
3. A modal opens with the full list of folders the user can access, including:
   - The **effective permission type** (resolved from all roles and direct grants).
   - The **contributing roles** — each role that has an entry for that folder, shown as a badge with its individual type.
   - A **"Specific"** badge (no role name) for folders granted via a direct user assignment rather than a role.

This view makes it straightforward to identify which role or direct grant is responsible for a given level of access. For example, if a user has `W` access to a folder that all their roles restrict to `R`, a "Specific" badge will confirm it comes from a direct grant.

> 💡 Use the **filter bar** at the top of the modal to isolate folders by permission type. For instance, filtering on `W` shows only folders where the user has full write access.

---

## Summary

```
User
 ├── Role A  ──► Folder 1: W,  Folder 2: R
 ├── Role B  ──► Folder 1: R,  Folder 3: ND
 ├── Allowed folder (direct grant) ──► Folder 2: W  (overrides role R → W)
 └── Forbidden folder ──► Folder 3: no access  (overrides role ND → blocked)

Result:
  Folder 1: R   (R beats W with the default rule; W with the most permissive rule)
  Folder 2: W   (direct grant overrides role-based R)
  Folder 3: —   (forbidden folder overrides role-based ND)
```

The effective permission on each folder is calculated independently, applying all three layers in priority order:

1. **Forbidden folder** — blocks the folder entirely, no matter what roles or direct grants say.
2. **Direct grant** — gives full write (`W`), overriding any role-based read-only on that folder.
3. **Role-based permission** — when multiple roles apply, they are combined with the selected rule (most restrictive by default).
