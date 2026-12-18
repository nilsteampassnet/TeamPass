---
paths:
  - "app/includes/libraries/teampassclasses/cryptomanager/**"
  - "app/vendor/teampassclasses/cryptomanager/**"
  - "app/sources/main.functions.php"
  - "app/sources/items.queries.php"
  - "app/sources/users.queries.php"
  - "app/sources/identify.php"
  - "app/sources/private_key_backup_logic.php"
  - "app/scripts/personal_sharekeys_logic.php"
  - "app/scripts/remediate_personal_sharekeys.php"
  - "app/scripts/repair_phpseclib_migration.php"
  - "app/scripts/background_tasks___worker.php"
  - "app/scripts/traits/{ItemHandler,UserHandler,MigrateUserHandler,PhpseclibV3Migration,SharekeysRepair}Trait.php"
  - "app/api/inc/encryption_utils.php"
  - "tests/Unit/*{Crypto,Sharekey,PrivateKeyBackup}*.php"
---

# Encryption Architecture

> Last updated: 2026-05-26 — Analysis in `workReadmeFiles/encryption-analysis.md`

## Two-Layer Encryption Model

1. **Application-Level** (Defuse PHP Encryption)
   - Master key stored in `TEAMPASS_SECRETS/SECUREFILE`
   - Used for: session data, settings.php DB password, misc settings, password history (`log_items.old_value`)

2. **User-Level** (RSA via phpseclib + AES)
   - Each user has an RSA public/private key pair (generated at account creation)
   - Private key stored encrypted in `teampass_users.private_key` (AES-encrypted with user's password via `CryptoManager::aesEncrypt`)
   - Items encrypted with a random **objectKey** (AES-256-CBC)
   - Each user gets a **sharekey**: the objectKey RSA-encrypted with the user's public key
   - Decryption chain: user password → AES-decrypt private key → RSA-decrypt sharekey → objectKey → AES-decrypt item data

## Item Encryption Flow

```
Save item:
1. doDataEncryption() → generate random objectKey (KEY_LENGTH=64 hex, 256-bit entropy — SEC-4),
                        AES-encrypt item data with objectKey
2. DB::insert('items', { pw: encrypted, pw_iv: '' })
   ↑ pw_iv is always '' (IV is fixed, not stored)
3. storeUsersShareKey($callerOnlyUserId=editor) [synchronous, caller-only — FUNC-1]:
   a. encryptUserObjectKey(objectKey, editorPublicKey)  ← 1×RSA only, no delete
      → CryptoManager::rsaEncrypt() with SHA-256/OAEP (phpseclib v3)
   b. batchUpsertSharekeys() → INSERT ... ON DUPLICATE KEY UPDATE
4. [Non-personal items] storeTask('new_item', ...) / createTaskForItem('item_update_create_keys', ...)
   → background task owns the fan-out to ALL eligible users + the deleteAll stale-key cleanup

Background task (background_tasks___worker.php) — FUNC-1: deleteAll=true, all_users_except_id=-1:
   → generateUserPasswordKeys() → storeUsersShareKey() for ALL eligible users (editor included) + deleteAll
   → generateUserFieldKeys()    → storeUsersShareKey() on 'sharekeys_fields'
   → generateUserFileKeys()     → storeUsersShareKey() on 'sharekeys_files'

Retrieve item:
1. SELECT share_key FROM teampass_sharekeys_items WHERE object_id=? AND user_id=?
2. decryptUserObjectKey(sharekey, userPrivateKey)
   → CryptoManager::rsaDecrypt(): try SHA-256 first, fallback SHA-1 (legacy v1)
3. doDataDecryption(encryptedData, objectKey) → plaintext
```

**Note:** `decryptUserObjectKeyWithMigration()` must be used in new code (auto-upgrades v1→v3 sharekeys).
`decryptUserObjectKey()` (non-migration-aware) is still present in many read paths — existing call sites to watch.

## AES Internals (current implementation — known weaknesses)

```php
// In CryptoManager::aesEncrypt() / aesDecrypt()
$cipher = new AES('cbc');
$cipher->setIV(str_repeat("\0", 16));         // ⚠ Fixed zero IV
$cipher->setPassword($objectKey, 'pbkdf2',
    'sha1',              // hash (sha1 for items, sha256 for private keys)
    'phpseclib/salt',    // ⚠ Fixed salt — never random
    1000                 // ⚠ Only 1000 iterations (NIST: 600 000+)
);
```

**Two legacy CBC formats (#5494).** Both use a zero IV, PBKDF2 with 1000 iterations and a 128-bit key:

| Written by | PBKDF2 hash | Salt |
|---|---|---|
| TeamPass up to 3.1 (phpseclib 1.x) | SHA-1 | `'phpseclib'` (the Rijndael default) |
| TeamPass 3.2 (phpseclib 3) | SHA-1 for items, fields and files; SHA-256 for private keys and backups | `'phpseclib/salt'` |

So "sha1" in `aesDecrypt()` is **not** the 1.x format. `aesDecrypt()`, `decryptAttachment()` and
`decryptAttachmentToStream()` try the 3.2 derivation, then the 1.x one, both with phpseclib 3: the
bundled `phpseclibV1/` is not needed to read AES data.

**Rule: never let phpseclib unpad a legacy value.** Its `unpad()` reads the last byte only, which a
wrong key satisfies 1 time in 16. Short 3.1 values were then read as garbage, and saved as such by
`doDataReEncryption()`. `CryptoManager::paddingLength()` checks every padding byte. Text must also be
UTF-8 with the 3.2 derivation (not with the 1.x one: old values may hold other encodings).

**Rule: pass `files.size` when reading an attachment.** Its content is binary, so a wrong key still
passes the padding check about 1 time in 256; the size then tells which derivation is right. It is only
a hint: an attachment copied by 3.1 is longer than its `files.size`, because the copy kept the padding.

Fixtures written with the 3.1.5 code: `tests/Fixtures/phpseclib1_data.json` (`Phpseclib1DataTest`).

**Stored columns:**
- `teampass_items.pw_iv` — exists in schema but always `''` (IV not stored, it's fixed)
- `teampass_categories_items.data_iv` — same, always `''`

These two columns are available without ALTER TABLE to store IV + salt metadata when the AES fix is applied.

**Planned AES improvement** (see `workReadmeFiles/encryption-analysis.md`, section 8):
- New format: `pw_iv = base64(version[1] + IV[16] + salt[32])`, `pw` = AES-GCM ciphertext
- Detection: `pw_iv = ''` → legacy format (backward-compatible lazy migration on item access)
- Sharekeys are **not affected** by this change (RSA layer is independent)

## The two copies of a private key

`users.private_key` sits next to `users.public_key`; `user_private_keys` holds the history, with one
current row (`is_current = 1`). Keys are **read** from the current row since 3.1.6.4
(`getUserCompleteData()` and every direct join). The LDAP re-encryption dialog reads `users` first, then every
key of the history that belongs to the account's public key (`openPrivateKeyWithPreviousPassword()`).

**Rule: write both, `users` first, then `insertPrivateKeyWithCurrentFlag()`.** Up to 3.1.6.3 several
writers only updated `users`, and the switch of the readers came without a data migration: 66 of the
86 accounts of #5494 signed in with an older key. `restoreCurrentPrivateKeys()`, called by
`upgrade_run_3.2.4.php`, aligns them.

**Rule: when the copies differ, `users.private_key` is right**, because it is written with the public key
the sharekeys are encrypted for. Two exceptions: a key of a few bytes (3.1.5
saved an empty one when it recovered an account from an empty backup, the real key is then only in the history), and
the TP account, which is checked with its own password (`tpPrivateKeyMustBeRestored()`).

## Sharekeys Database Tables

Identical schema, one per object type:
- `teampass_sharekeys_items` — items
- `teampass_sharekeys_fields` — custom fields
- `teampass_sharekeys_files` — attached files
- `teampass_sharekeys_logs` — log entries (maintained during key regeneration; not used for password history display)
- `teampass_sharekeys_suggestions` — suggestions

```sql
object_id INT, user_id INT, share_key TEXT,
encryption_version TINYINT(1)  -- 1 = phpseclib v1 (SHA-1), 3 = phpseclib v3 (SHA-256)
```

**Password history note:** `log_items.old_value` (previous passwords) is encrypted with the
application master key (Defuse/SECUREFILE), NOT with per-user RSA sharekeys. `sharekeys_logs`
is maintained for key-regeneration flows, not for history display decryption.

---

## phpseclib Version Management (v1 ↔ v3)

TeamPass supports two versions of phpseclib simultaneously for backward compatibility.

| | phpseclib v1 (legacy) | phpseclib v3 (current) |
|---|---|---|
| Location | `/includes/libraries/phpseclibV1/` | `/vendor/phpseclib/` (Composer) |
| RSA class | `Crypt_RSA` | `phpseclib3\Crypt\RSA` |
| RSA padding | OAEP + SHA-1 + MGF1-SHA1 | OAEP + SHA-256 + MGF1-SHA256 |
| AES class | `Crypt_AES` | `phpseclib3\Crypt\AES` |
| AES PBKDF2 hash / salt | SHA-1 / `'phpseclib'` | SHA-1 or SHA-256 / `'phpseclib/salt'` |
| `encryption_version` | 1 | 3 |

**CryptoManager** (`/includes/libraries/teampassclasses/cryptomanager/src/CryptoManager.php`) is the single entry point — never call phpseclib directly:

```php
CryptoManager::rsaEncrypt(string $data, string $publicKey): string
CryptoManager::rsaDecrypt(string $data, string $privateKey, bool $tryLegacy = true): string
CryptoManager::rsaDecryptWithVersionDetection(string $data, string $privateKey): array
CryptoManager::rsaDecryptWithVersion(string $data, string $privateKey, int $version): string
CryptoManager::aesEncrypt(string $data, string $key, string $mode = 'cbc', string $hash = 'sha1'): string
CryptoManager::aesDecrypt(string $data, string $key, string $mode = 'cbc', string $hash = 'sha1'): string
CryptoManager::aesDecryptWithVersionDetection(string $data, string $password, string $mode = 'cbc'): array
CryptoManager::generateRSAKeyPair(int $bits = 4096): array
```

**Fallback chain:**
```
rsaDecrypt(sharekey, privateKey)
  → Try phpseclib v3 + SHA-256/OAEP → Success? Return result
  → Failure → Try phpseclib v1 + SHA-1/OAEP → Return result (or '' on total failure)
```

**Auto-migration on item access** (`decryptUserObjectKeyWithMigration()` in `sources/main.functions.php:3792`):
```
decryptUserObjectKeyWithMigration(encryptedKey, privateKey, publicKey, sharekeyId, sharekeyTable)
  → rsaDecryptWithVersionDetection() → {data, version_used}
  → If version_used == 1:
      migrateSharekeyToV3()  ← re-encrypt with v3 (SHA-256)
      UPDATE sharekeys SET share_key=<new>, encryption_version=3
  → Return decrypted objectKey (transparent to caller)
```

**Key functions in `sources/main.functions.php`:**

| Function | Line | Purpose |
|---|---|---|
| `doDataEncryption()` | ~3555 | AES-encrypt item data, generate random objectKey |
| `doDataDecryption()` | ~3581 | AES-decrypt item data with objectKey |
| `teampassDecryptPasswordValue()` | ~3687 | Decrypt + normalize legacy HTML-encoded passwords |
| `encryptUserObjectKey()` | ~3710 | RSA-encrypt objectKey with user public key |
| `decryptUserObjectKey()` | ~3743 | RSA-decrypt sharekey (v3 + v1 fallback, no migration) |
| `decryptUserObjectKeyWithMigration()` | ~3792 | Decrypt + auto-migrate v1→v3 (**use this in new code**) |
| `migrateSharekeyToV3()` | ~3862 | Re-encrypt a single sharekey to v3 |
| `encryptPrivateKey()` | ~2940 | AES-encrypt user private key with password |
| `decryptPrivateKey()` | ~2861 | AES-decrypt private key (2-pass: raw pwd then xss_clean pwd) |
| `decryptPrivateKeyWithMigration()` | ~2984 | Decrypt + auto-migrate private key to v3 AES |
| `migrateAllUserKeysToV3()` | ~3105 | Re-encrypt private_key + backup to SHA-256 |
| `storeUsersShareKey()` | ~4068 | Create/update sharekeys for all eligible users |
| `batchUpsertSharekeys()` | ~4198 | Batch INSERT...ON DUPLICATE KEY UPDATE (chunks of 100) |
| `insertOrUpdateSharekey()` | ~4164 | Upsert a single sharekey row in DB |
| `uniqidReal()` | ~2718 | CSPRNG key generator (random_bytes → hex) |

**storeUsersShareKey() behavior** (SEC-8 fixed — commit `32a82be8d`; FUNC-1 caller-only added 2026-06-17 — branch `improve/encryption-mecanisms`):
- **`$post_folder_is_personal === 1` (personal object)** → owner-only branch (evaluated **first**): creates a sharekey **only for the owner and for `TP_USER_ID`** (server-side recovery), then (when `deleteAll=true`) removes any foreign sharekey left on the object. This restores invariant I1 at creation. Consistent with `EnsurePersonalItemHasOnlyKeysForOwner()` and the `migrate_user_personal_items` trait, which both keep `TP_USER_ID`. The `$callerOnlyUserId` param is ignored here (personal branch returns first).
- **`$callerOnlyUserId !== -1` (public object, caller-only — FUNC-1)** → creates the sharekey **only for that one user** (the editor), with the same FUNC-3 per-user try/catch, and **never deletes anything** (`deleteAll` ignored). Used by the synchronous create/update HTTP path so the editor reads his change with a single RSA op; the full fan-out + cleanup is deferred to the background task. Reached only for public objects (personal returns above).
- **`$post_folder_is_personal === 0` (public object), no caller-only** → all-eligible-users path (used by the **background fan-out** and by move/copy):
  - Queries all active users with a non-empty public key
  - Excludes special user IDs: `OTV_USER_ID`, `SSH_USER_ID`, `API_USER_ID`, and optionally `all_users_except_id`
  - Calls `encryptUserObjectKey()` for each user → RSA-4096 per user. **FUNC-3 (Phase 4):** each user is wrapped in a per-user try/catch — a failing RSA encryption (invalid public key) is logged and skipped, the user is left out of `$processedUserIds`, and the batch continues for everyone else.
  - Batch-upserts all rows, then deletes stale sharekeys for users no longer eligible. **FUNC-3 guard:** if eligible users existed but *every* encryption failed, the deleteAll is skipped (it would otherwise wipe all keys and orphan the object — invariant I4).
- ⚠ **`$onlyForUser` (5th param) is DEPRECATED and ignored.** It is **not** the owner-only trigger: every caller historically passed `true` (including on public paths — `update_item` pw/fields), so it is unreliable. The authoritative signal is `$post_folder_is_personal`. Branching on `$onlyForUser` would silently under-distribute public items.
- **Caller contract:** the personal flag must reflect the real folder. **Rule: derive it server-side from the target folder with `getFolderIdentityWithPersonalFlag()`, never from the client** — web `new_item`/`update_item` did until #5469 (the form sent the flag of the *browsed* folder while the folder id came from its dropdown); the form no longer sends it and `ItemPersonalFlagSourceTest` guards it. API (`ItemModel.php`) and import derive it from `personal_folder` server-side and pass `apiUserId` so the owner-only branch resolves the right owner. A web `update_item` folder change across the personal boundary gets the move treatment: personal→shared calls `movePersonalItemToSharedFolderSynchronously()` before the rest of the save; shared→personal goes through the LAPR move guard, `EnsurePersonalItemHasOnlyKeysForOwner()` and skips the fan-out task.
- `deleteAll=TRUE` IS active in the personal branch (foreign-key cleanup) and the all-eligible-users branch (stale-key cleanup); the caller-only branch ignores it.
- **FUNC-1 — fan-out moved off the HTTP thread (2026-06-17):** public `create_item`/`update_item` (web) pass `$callerOnlyUserId = user-id` → only the editor's sharekey is written synchronously (1×RSA). The background task then distributes to everyone and owns the cleanup: `ItemHandlerTrait::generateUserPasswordKeys/FieldKeys/FileKeys` now pass `deleteAll=true`, and `createTaskForItem()` sets `all_users_except_id = -1` so the editor stays in the fan-out's `$processedUserIds` (otherwise `deleteAll` would wipe the key the sync pass just created). **Trade-off:** on a public **update**, other users hold a stale sharekey (old objectKey) until the fan-out completes; `triggerBackgroundHandler()` fires immediately and FUNC-4 guarantees convergence. Personal items are unaffected (owner-only branch, no background task). The API create path (`ItemModel.php`) still distributes synchronously — its `new_item` task benefits from the `deleteAll=true` fan-out but the caller-only optimization was not applied there (out of FUNC-1 scope).

**Existing-data remediation (SEC-8):** `/scripts/remediate_personal_sharekeys.php` (`--dry-run` by default) strips foreign sharekeys from personal items created before the fix. Owner-only decision logic lives in the DB-free module `/scripts/personal_sharekeys_logic.php` (unit-tested by `tests/Unit/PersonalSharekeysLogicTest.php`). Admin runbook: `docs/install/security-hardening.md`.

**Key generation and personal objects (#5392):** a key generation (`handleUserKeys()` →
`create_user_keys`, owner = `TP_USER`) re-keys a personal object **only through its TP_USER
sharekey** — steps 20/30/40/60 of `UserHandlerTrait` all read the owner's sharekey, never the
user's own one (it is on the replaced key pair). A personal object **without** a TP_USER sharekey
(typically a 2.x item converted before `56be89835`) is left on the previous key pair: it is
*stranded*. Everything downstream keys off that definition — `TP_USER has no non-empty sharekey`:
- step 99 raises `encrypt_personal_items_with_new_password` only when stranded items exist;
- the recovery dialog (`user_only_personal_items_encryption`, or the LDAP card in state
  `encrypt_personal_items`) → `findValidPreviousPrivateKey()` (never the current key pair, tested
  on stranded sharekeys first) → `queuePersonalItemsRecoveryTask()` → a `create_user_keys` task in
  `only_personal_items` mode: `rekeyPersonalSharekeyFromPreviousKey()` opens the **user's own**
  sharekey with the previous private key, re-encrypts it with the current public key and backfills
  the missing TP_USER sharekey. A sharekey the previous key cannot open is **never overwritten**.
- "I no longer remember my previous password" blanks the stranded sharekeys only.

**Migration of personal items at sign-in (#5493):** the first password sign-in of an account older than
3.1.5 queues `migrate_user_personal_items`, which opens the user's own sharekeys with the session
private key and adds the TP_USER ones. **Rule: a sign-in can succeed without a private key**
(`recrypt-private-key`, `generate-keys`...), so anything run after it must check the key first.
**Rule: never write a sharekey from an empty object key** - `decryptUserObjectKey()` returns `''` when
the key does not open, and the stored sharekey is often the only copy. Up to 3.2.5.0 this task
overwrote it with `''`, which lost the personal items. Guard: `PersonalItemsMigrationTest`.

**The TP account key (#5424):** its password sits in `users.pw` encrypted with the instance key, its
private key in the current `user_private_keys` row. An instance runs for years without noticing it
no longer opens - item fan-out only needs public keys - while every key generation and every repair
depends on it. **Rule: read it through `tpUserKeyDiagnosis()`**, which names the broken link
(`tpUserKeyStatus()`: account / password / private key missing / private key unreadable).
`handleUserKeys()` refuses a generation that would replace the key pair of a user still holding
sharekeys (`userKeysGenerationBlockedByTpKey()`), and the `create_user_keys` steps 20-60 throw
(`assertOwnerPrivateKeyOpens()`) instead of writing sharekeys that open nothing. The Tools rebuild
(`rebuildTpUserKeyPair()`) is refused while the key opens, and deletes every TP sharekey: a stale
one would pass for a valid reference key in the analysis and the owners' personal-items repair.

**Rule: in `sharekeys_files`/`_fields`/`_logs`, `object_id` is a files / categories_items / log_items
id, never an items id** — join through that table to reach `items.perso`.

**Rule: the owner of a personal item is the owner of the personal tree holding it (the root
folder's numeric title), never its creator** — a shared item moved into a personal folder keeps the
`at_creation` entry of whoever created it. Narrowing to the creator deleted the owner's own key at
every save (#5407). `purgeUnnecessaryKeysForUser()` and its installer copy (every upgrade, daily
personal folders task) did it too until #5493: they select by personal tree and leave an item alone
when its owner holds no key (`PersonalSharekeysPurgeTest`). `EnsurePersonalItemHasOnlyKeysForOwner()` receives the editor, checks that they
own the tree, and deletes nothing unless `userHoldsEveryItemSharekey()` confirms they hold every key.
The Tools repair (`restorePersonalScopeSharekeys()`) still cross-checks the tree owner against
`at_creation`, but accepts an owner who wrote the item's latest `at_moved` log
(`personalOwnerConflictsForRepair()`), which is what lets it repair the items #5407 damaged. An
edit-form folder change logs `at_category`, not `at_moved`, so those items stay skipped. The bulk
remediation script keeps the strict creator rule: it only deletes keys, so skipping is its safe side.

**Rule: never delete the last usable keys of an object.** A foreign sharekey on a personal object is
removed only when the owner holds a non-empty key on **that same object** (item, field, file, log,
passkey — holding the item key proves nothing about its fields). On a 3.0.x database the foreign keys
can be the only copies left (#5493: owner key lost, no TP key, 14 other holders), and every upgrade
runs these deletions. Applies to the two purges, the 3.2.1 remediation (`remediatePersonalSharekeys()`,
reports `[KEEP]` / `foreign_kept`, `PersonalSharekeysRemediationTest`) and any new cleanup. Same for the
duplicate cleanups of the upgrade (`cleanDuplicateSharekeys()`, `removeDuplicateSharekeys()`): an
empty `share_key` never wins over a usable one.

**Forced batch migration** (background tasks via `/scripts/traits/PhpseclibV3MigrationTrait.php`):
- Migrates all v1 sharekeys for a user in batches of 100
- Triggered when `teampass_users.phpseclibv3_migration_completed = 0`
- Covers tables: `sharekeys_items`, `sharekeys_logs`, `sharekeys_fields`, `sharekeys_files`, `sharekeys_suggestions`
- Diagnostic/repair: `/scripts/repair_phpseclib_migration.php`

**Rule: always use `decryptUserObjectKeyWithMigration()` in new code** — never call `rsaDecrypt()` directly for sharekeys.

**Rule: applies to custom field sharekeys too** — SELECT must include `increment_id` so the migration function can update the row in place.

---

## Custom Fields Encryption

Custom fields (`teampass_categories`) can be individually encrypted (`encrypted_data = 1`).

**Tables:**
- `teampass_categories` — field definitions (`encrypted_data` flag, `type`, `masked`, etc.)
- `teampass_categories_items` — field values per item (`data`, `data_iv`, `encryption_type`, `field_id`, `item_id`)
- `teampass_sharekeys_fields` — per-user sharekeys; `object_id` references `categories_items.id` (not `categories.id`)

**`encryption_type` in `teampass_categories_items`:**
- `'not_set'` — plaintext
- `TP_ENCRYPTION_NAME` — AES-encrypted; a sharekey must exist in `sharekeys_fields`

**Encryption flow (save/update):**
```
1. Encrypt before INSERT:
   doDataEncryption($plaintext) → {encrypted, objectKey}
   INSERT categories_items (data=encrypted, data_iv='', encryption_type=TP_ENCRYPTION_NAME)  ← atomic
   $newId = DB::insertId()
2. storeUsersShareKey('sharekeys_fields', ..., $newId, objectKey)
```

**Rule: always encrypt before INSERT** — never insert plaintext and update afterwards.

**Decryption flow (read):**
```php
$userKey = DB::queryFirstRow(
    'SELECT share_key, increment_id FROM teampass_sharekeys_fields
     WHERE user_id = %i AND object_id = %i',
    $userId, $categoriesItemsId
);
$objectKey = decryptUserObjectKeyWithMigration(
    $userKey['share_key'], $privateKey, $publicKey,
    intval($userKey['increment_id']), 'sharekeys_fields'
);
$plaintext = doDataDecryption($row['data'], $objectKey);
```

**Move item: personal folder → public folder**

**Rule: never reimplement this transition — call `movePersonalItemToSharedFolderSynchronously()`**
(`sources/main.functions.php`). It is the single implementation shared by the web `move_item`,
the web `mass_move_items` and the API `PUT /item/update`.

```
Phase 1 — read-only, OUTSIDE the transaction (decryption is the slow part):
  1. load item + resolve source/target personal flags via getFolderIdentityWithPersonalFlag()
  2. load the caller public key
  3. decryptUserObjectKeyWithMigration() on sharekeys_items / _fields / _files
     → any missing or undecryptable key throws; nothing has been written yet

Phase 2 — transaction:
  4. SELECT ... FOR UPDATE on the items row alone (no join: a join would also lock the folder)
  5. revalidate id_tree + updated_at against phase 1 → RuntimeException on concurrent change
  6. storeUsersShareKey() ×3 families (personal=0, deleteAll=true, apiUserId=caller)
  7. UPDATE items SET id_tree, perso=0, updated_at
  8. COMMIT
```

**Rule: the fan-out stays inside the transaction.** Writing foreign sharekeys before the folder
change is committed would leave them on an item that is still personal if anything fails —
invariant I1 (SEC-8). The rollback is what guarantees that never happens.

**Rule: a missing source key aborts the move — it never deletes data.** The pre-3.2.2 web path
deleted the `categories_items` row when the moving user had no field sharekey; that is gone.
The item stays personal and the user is told to run the encryption-keys repair task
(`error_move_missing_sharekey`).

**Personal-flag resolution:** `getFolderIdentityWithPersonalFlag()` mirrors
`ItemModel::getFolderSettings()` — a folder counts as personal when its own `personal_folder`
column is set **or** when it sits inside a personal root (`nleft`/`nright` containment). Both
sides must use it, otherwise a legacy personal subfolder whose own flag was never written makes
the caller enter the branch and the callee reject the move.

**Exception contract** (`UnexpectedValueException` extends `RuntimeException` — order the
catches accordingly):

| Exception | Meaning | Web | API |
|---|---|---|---|
| `UnexpectedValueException` | source key missing/unusable | `error_move_missing_sharekey` | `422` |
| `RuntimeException` | item changed during preparation | `error_item_currently_being_updated` | `409` |
| `InvalidArgumentException` | not a personal→shared move, item/folder missing | `error_unknown` | `422` |

**Rule: the helper performs no authorization check.** Callers own it (web:
`getCurrentAccessRights()` + `user-accessible_folders`; API: `FolderAccessModel`).

**Post-commit effects** — `finalizeItemMoveSideEffects()`: `at_moved` log, item cache refresh,
source/destination folder counters, `item_moved` WebSocket event to both folders. The cache and
counter steps are switchable (`$refreshCache`, `$adjustCounters`) so `mass_move_items` can batch
them once for the whole selection.

**Not covered:** `sharekeys_logs` are intentionally not redistributed (password history is
encrypted with the application master key, so history display is unaffected).

**Orphaned sharekey invariant:** a `categories_items` row with `encryption_type = TP_ENCRYPTION_NAME` must always have at least one corresponding row in `sharekeys_fields`. If violated, the encrypted value cannot be recovered — the move is refused so an operator can repair the keys.

---

## Personal Access Tokens (OAuth2 API access)

OAuth2/SSO users cannot use the password+apikey API path: the API needs the cleartext
password to AES-decrypt the RSA private key (`decryptPrivateKey()`), and OAuth2 users have no
usable password (their `pw` is a hash of the non-secret 64-bit `hashUserId(oid)`). A **Personal
Access Token (PAT)** solves this without weakening anything — it is a second, token-unlockable
copy of the private key, **independent of the RSA sharekey layer**.

**Admin gate:** `oauth2_api_enabled` (setting, default `0`; Settings → OAuth2). Independent of and
additional to the global `api` setting. Off ⇒ no token can be generated or used.

**Table** `teampass_api_tokens` (one row per token/device — created in `run.step5.php` and
`upgrade_run_3.2.0.php`):

```sql
id, user_id, token_hash VARCHAR(64) UNIQUE, wrapped_private_key TEXT,
salt VARCHAR(64), label, created_at, expires_at, last_used_at
```

**Crypto contract (authoritative — server owns both sides):**
```
T          = bin2hex(random_bytes(32))                                    # 64 hex, shown ONCE
token_hash = hash('sha256', T)                                            # DB lookup key
salt       = bin2hex(random_bytes(16))                                    # per token
K          = hash_hkdf('sha256', T, 32, 'teampass-extension-token-v1', hex2bin(salt))   # 32 bytes
wrapped_pk = encrypt_with_session_key($privateKeyClear, K)               # AES-256-GCM (reused helper)
```
Reuses `encrypt_/decrypt_with_session_key()` in `app/api/inc/encryption_utils.php` — no new
primitive. Deterministic `K` ⇒ same key on generation and on auth.

**Generation** (`app/sources/users.queries.php`, `generate_extension_token`): only when
`api=1 && oauth2_api_enabled=1 && session auth_type='oauth2'` and the cleartext private key is in
`$session->get('user-private_key')` (the issuance gate). Returns `T` once; stores only
`token_hash` + `wrapped_private_key` + `salt`.

**Authentication** (`AuthModel::getUserAuthByToken()` ← `POST /api/authorizeToken`): re-checks the
gate, the `^[a-f0-9]{64}$` format, bruteforce, that the user exists / `api_enabled=1` /
`auth_type='oauth2'`; looks up by `sha256(T)`; derives `K`; `decrypt_with_session_key()` → cleartext
private key → `issueJwtForUser()` (the shared tail extracted from the password path). On success
updates `last_used_at`.

**Security properties:** server stores only `sha256(T)` + token-wrapped key + salt → a DB dump
alone cannot decrypt; `T` is 256-bit (bypasses the 64-bit `hashUserId`); AES-256-GCM is
authenticated; revocable per device; optional `expires_at`; same bruteforce + `tp_src=api` logging
as the password path; body-only credentials, HTTPS only. The RSA sharekey layer is **untouched** —
PATs only add an alternate unlock of the existing private key.

---

## Transparent Key Recovery Backup

Lets a user whose password changed outside TeamPass (LDAP/AD, OAuth2) log in without the
"previous password" dialog: `attemptTransparentRecovery()` opens a second copy of the private key,
re-encrypts it with the new password, and rewrites the backup.

**Columns** (`teampass_users`): `user_derivation_seed` (64 hex, plaintext), `private_key_backup`,
`key_integrity_hash` (`HMAC-SHA256(seed . public_key, SECUREFILE)`, tamper detection only).

**Stored format** (GHSA-fv78-jwjv-pj25, fixed after 3.2.2.6):
```
derivedKey         = PBKDF2-SHA256(hex2bin(seed), sha256(public_key), transparent_key_recovery_pbkdf2_iterations, 32)
inner              = base64(CryptoManager::aesEncrypt(PEM, derivedKey, 'cbc', 'sha256'|'sha1'))
private_key_backup = 'sealed:v1:' . Defuse::encrypt(inner, SECUREFILE key)
```
Every input of `derivedKey` sits in the users row, so the inner layer alone protects nothing
against a database dump — before the fix, a dump was enough to recover every private key holding a
backup. The Defuse seal with the instance key is what needs `TEAMPASS_SECRETS`, the same
protection as `users.pw` and `log_items.old_value`.

**Rule: read and write `private_key_backup` only through `encryptPrivateKeyBackup()` /
`decryptPrivateKeyBackup()`** (`main.functions.php`) — never call `deriveBackupKey()` directly.
Seal/unseal live in the DB-free `app/sources/private_key_backup_logic.php`; the sentinel
`tests/Unit/PrivateKeyBackupSealTest.php` fails if `deriveBackupKey()` is called anywhere else.

**Migration:** `upgrade_run_3.2.2.php` seals every legacy backup in place, without opening it (no
private key is decrypted), skipping rows already sealed — replayable. A legacy value still decrypts
(`privateKeyBackupUnseal()` passes it through) and is sealed at its next write. Database dumps
taken before the upgrade remain exploitable: only rotating the stored secrets protects against them.

---

## Known Security Weaknesses (to address)

See full analysis in `workReadmeFiles/encryption-analysis.md` and the phased improvement
roadmap in `workReadmeFiles/encryption-improvement-roadmap.md`.

Status legend: ✅ fixed · ⬜ open. Phase 1 (commit `32a82be8d`) closed SEC-8, SEC-7, FUNC-5, FUNC-6.

| ID | Issue | Location | Priority | Status |
|---|---|---|---|---|
| SEC-8 | Personal item sharekeys distributed to ALL users at creation | `main.functions.php:4269`, `items.queries.php:480-530` | 🔴 Critical | ✅ Phase 1 — personal ⇒ owner + `TP_USER_ID` only |
| SEC-1 | Fixed zero IV in AES-CBC | `CryptoManager.php:199,262` | 🔴 Critical | ⬜ Phase 2 |
| SEC-2 | PBKDF2 only 1 000 iterations | `CryptoManager.php:205,268` | 🟠 High | ⬜ Phase 2 |
| SEC-3 | Fixed PBKDF2 salt `'phpseclib/salt'` | `CryptoManager.php:205,268` | 🔴 Critical | ⬜ Phase 2 |
| SEC-4 | objectKey only 64-bit entropy (`KEY_LENGTH=16`) | `include.php:46` | 🟠 High | ✅ Phase 3 — `KEY_LENGTH=64` ⇒ 256-bit objectKeys; backward-compatible (old 16-hex keys still decrypt) |
| SEC-5 | AES-CBC without authentication (no MAC/GCM) | `CryptoManager.php` | 🔴 Critical | ⬜ Phase 2 |
| SEC-6 | Password history encrypted with master key, not per-user RSA | `items.queries.php:1211` | 🟡 Moderate | ⬜ Phase 5 |
| SEC-7 | `decryptUserObjectKey()` (non-migration) used in 12 read call sites | `items.queries.php` | 🟠 High | ✅ Phase 1 — all 12 on `decryptUserObjectKeyWithMigration()` |
| FUNC-1 | N×RSA-4096 synchronous in HTTP thread during `create_item`/`update_item` | `items.queries.php`, `main.functions.php` | 🟡 Performance | ✅ Phase 4 — public create/update now distribute the editor's sharekey only (1×RSA) via the new `storeUsersShareKey($callerOnlyUserId)` branch; the full fan-out + `deleteAll` cleanup moved to the background task (`ItemHandlerTrait` fan-out now `deleteAll=true`, `createTaskForItem` `all_users_except_id=-1`) |
| FUNC-3 | `encryptUserObjectKey()` throws RuntimeException with no per-user catch in batch loop | `main.functions.php` | 🟡 Resilience | ✅ Phase 4 — per-user try/catch in both `storeUsersShareKey()` branches; failed user skipped + logged, kept out of `$processedUserIds`; total-failure guard prevents wiping all keys (I4) |
| FUNC-4 | No retry logic for failed background subtasks | `background_tasks___worker.php` | 🟡 Resilience | ✅ Phase 4 — `retry_count`/`max_retries` on `background_subtasks`; failed subtask re-queued (paced by the handler resource-key guard, capped at 3) and parent task reset for re-pickup |
| FUNC-5 | `$onlyForUser` ignored in `storeUsersShareKey()` (was root cause of SEC-8) | `main.functions.php:4269` | 🔴 (reclassified) | ✅ Phase 1 — `$post_folder_is_personal` now effective; `$onlyForUser` deprecated |
| FUNC-6 | No DB transaction wrapping item INSERT + creator sharekey creation | `items.queries.php` | 🟡 Consistency | ✅ Phase 1 — `create_item` wrapped in a transaction |

**Fixing SEC-1/3/5 does not affect sharekeys** — the RSA layer is independent. Only `items.pw`,
`categories_items.data`, and `users.private_key` need re-encryption. The `pw_iv` and `data_iv`
columns (already in schema, currently `''`) can store the new format metadata without ALTER TABLE.
Migration strategy: lazy on-access, identical pattern to phpseclib v1→v3 migration already in place.

**Implementation details for all fixes:** see `workReadmeFiles/encryption-analysis.md`, section 10.
