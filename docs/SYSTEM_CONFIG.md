# System configuration contract

All API and integration settings live in `SYSTEM_CONFIG` in MariaDB. No base URL, API key, timeout, hostname or feature toggle is hardcoded in PHP, in the Android app, or in a `.env` file. This document is the contract between the schema (`db/schema.sql`), the loader (`src/Config/SystemConfig.php`), the sync job, and the Android client.

---

## 1. Why a table, and not `.env`

The report is graded on configuration and administration. A settings table gives you things `.env` cannot:

- **Auditable change history** — every edit writes a `CONFIG_UPDATED` row to `AUDIT_TRAIL`, with the admin's `user_id`.
- **Runtime changes without a deploy** — flip `aed.external.enabled` from the portal, no SSH, no service restart.
- **One source of truth** for the app, the portal and the sync job.
- **A demonstrable admin surface** — a Settings page that actually does something.

---

## 2. Row shape

| Column | Purpose |
|---|---|
| `config_group` | `APP`, `API`, `AED_SOURCE`, `MAP`, `NOTIFY`, `SECURITY`, `DEMO` |
| `config_key` | dotted unique key, e.g. `aed.external.base_url` |
| `config_value` | plaintext, or base64(nonce ‖ secretbox) when `value_type = 'SECRET'` |
| `value_type` | `STRING`, `INT`, `BOOL`, `JSON`, `SECRET` — drives casting and encryption |
| `is_public` | 1 = safe to hand to the Android app via `/api/bootstrap` |
| `description` | operator-facing help text, rendered on the Settings page |
| `updated_by` | FK to `SYSTEM_USER`; `NULL` for values written by the sync job |

`value_type` is the important column. `SystemConfig::getInt()` casts, `getBool()` parses the usual truthy strings, `secret()` **refuses** to return a row that is not typed `SECRET`.

---

## 3. Secret handling

```
/etc/aedfinder/config.key     mode 0600, owned by www-data
       │  base64 of 32 random bytes
       ▼
hkdf-sha256(material, info = "aedfinder.config:<config_key>", len = 32)
       │
       ▼
sodium_crypto_secretbox(plaintext, nonce, derived_key)
       │
       ▼
base64(nonce ‖ ciphertext)  →  SYSTEM_CONFIG.config_value
```

Three properties worth stating in the report:

1. **The key is not in the database.** `mysqldump` alone leaks nothing usable. This is the difference between encryption and decoration.
2. **The key file must be `0600`.** `SystemConfig` throws if group or other bits are set — file permissions become an enforced control, not a recommendation.
3. **Per-key HKDF binding.** Each setting gets a distinct derived key via `hkdf(material, info = config_key)`, so a ciphertext copied from one row cannot be replayed under another key name.

### First-run setup

```bash
sudo install -d -o www-data -g www-data -m 0750 /etc/aedfinder
sudo -u www-data php tools/gen_config_key.php /etc/aedfinder/config.key
sudo chmod 600 /etc/aedfinder/config.key
sudo chown www-data:www-data /etc/aedfinder/config.key
ls -l /etc/aedfinder/config.key      # -rw------- 1 www-data www-data
```

Set `AED_CONFIG_KEY_FILE` if the path differs. Losing this file means re-entering every secret; it does **not** mean losing data. Back it up separately from the database, never in the same archive.

---

## 4. Key catalogue

### AED_SOURCE — who owns the AED registry

| Key | Type | Public | Meaning |
|---|---|---|---|
| `aed.source_mode` | STRING | no | `MANUAL` = hospital staff only; `API` = external only; `HYBRID` = both, manual wins on conflict |
| `aed.external.enabled` | BOOL | no | master switch for the sync job |
| `aed.external.base_url` | STRING | no | upstream origin, no trailing slash |
| `aed.external.path` | STRING | no | list endpoint path, default `/v1/aed` |
| `aed.external.api_key` | **SECRET** | no | bearer token / API key |
| `aed.external.auth_header` | STRING | no | header the upstream expects, default `Authorization` |
| `aed.external.sync_interval_min` | INT | no | how often the systemd timer fires |
| `aed.external.last_run_at` | STRING | no | written by the job |
| `aed.external.last_result` | STRING | no | `ok` or the error text, shown on the Settings page |

This is the answer to "AED data filled by the hospital or by API integration": `AED_LOCATION.source` records provenance per row (`MANUAL`, `IMPORT`, `EXTERNAL_API`), and `(source, external_ref)` is a unique key so repeated syncs upsert instead of duplicating. Manual rows are never overwritten by a sync.

### API — how the Android app talks to you

| Key | Type | Public | Meaning |
|---|---|---|---|
| `api.base_url` | STRING | **yes** | origin the app calls |
| `api.timeout_ms` | INT | **yes** | client-side timeout |
| `api.rate_limit_per_min` | INT | no | per-token budget, enforced in PHP |
| `api.token_ttl_min` | INT | no | bearer token lifetime |
| `api.min_accuracy_m` | INT | no | reject fixes worse than this |
| `api.alert_rate_limit_min` | INT | no | max SOS posts per phone per 10 min |

### MAP, NOTIFY, SECURITY, DEMO, APP

`map.tile_url` points at OpenStreetMap raster tiles — no API key, no billing, works on a demo phone with mobile data. `notify.emergency_number` is `999`; the SMS channel exists in config but is **off by default and never on the demo path**. `demo.*` toggles stay `false` in anything you present.

---

## 5. Consumption paths

**Portal pages (PHP):**
```php
$cfg = new SystemConfig($pdo);
$tz  = $cfg->getString('security.tunnel_hostname');
```

**THE SYNC JOB** (`bin/aed-sync.php`, run by an `aed-sync.timer`):
```php
if (!$cfg->getBool('aed.external.enabled')) exit(0);
$url = rtrim($cfg->getString('aed.external.base_url'), '/') . $cfg->getString('aed.external.path');
$res = $client->get($url, [
    $cfg->getString('aed.external.auth_header') => 'Bearer ' . $cfg->secret('aed.external.api_key'),
]);
// upsert by (source, external_ref); record outcome back into config
$cfg->set('aed.external.last_run_at', date(DATE_ATOM));
$cfg->set('aed.external.last_result', $ok ? 'ok' : $err);
```

**ANDROID — `GET /api/bootstrap`:**
```json
{
  "app.name": "AEDFinder",
  "api.base_url": "https://aedfinder.example",
  "map.tile_url": "https://tile.openstreetmap.org/{z}/{x}/{y}.png",
  "map.attribution": "© OpenStreetMap contributors",
  "notify.emergency_number": "999",
  "map.default_zoom": 16
}
```
served from `$config->publicConfig()`. Secrets and internal limits cannot leak through this route by construction, because the filter is `is_public = 1 AND value_type <> 'SECRET'`.

---

## 6. Rules for adding a setting

1. Add the row to `db/seed.sql` with a group, a type, and a `description`.
2. If it is a credential, type it `SECRET` — never `STRING` with a key-ish name.
3. If the Android app needs it, `is_public = 1`; otherwise it stays server-side.
4. Read it through `SystemConfig`, never through `getenv()` or a literal.
5. Anything the operator can break gets a `description` and appears on the Settings page.

---

## 7. What this buys you in the report

- Setup-and-configuration section: permissioned key file, `ls -l` evidence, `journalctl` for the sync timer.
- A Settings page that writes `CONFIG_UPDATED` rows you can then show on the Audit Trail page — one demo that proves configuration, RBAC and audit together.
- A defensible answer to "what happens when the AED API changes?" — an admin edits two rows, no redeploy.
