# AEDFinder & Hospital Alert System

A campus AED (automated external defibrillator) network plus a hospital
alert loop. A bystander presses SOS on an Android phone; the server
stores the alert immediately, resolves the nearest available AED, and the
receiving hospital's emergency department sees it on a live web board and
records the dispatch.

- **Build plan:** [`docs/BUILD_PLAN.md`](docs/BUILD_PLAN.md)
- **Configuration contract:** [`docs/SYSTEM_CONFIG.md`](docs/SYSTEM_CONFIG.md)
- **Local setup:** [`docs/DEV_SETUP.md`](docs/DEV_SETUP.md)
- **Server deployment:** [`docs/SERVER_SETUP.md`](docs/SERVER_SETUP.md)
- **Decisions and defects found:** [`docs/IMPLEMENTATION_NOTES.md`](docs/IMPLEMENTATION_NOTES.md)

Target stack: **Debian 12 · Apache 2.4 `mpm_event` · php8.2-fpm ·
MariaDB 10.11 · Cloudflare Tunnel**, Android client in native Java.
Local development runs on Windows with Laragon's PHP and a MariaDB
service; nothing in the PHP source is platform-specific except one
documented file-mode check.

---

## What is built

| Area | State |
|---|---|
| Schema — 9 tables, supertype/subtypes, view, stored procedure | complete (`db/schema.sql`) |
| Least-privilege grants + append-only audit enforcement | complete and verified (`db/grants.sql`) |
| Seed data for demo | complete (`db/seed.sql`) |
| `SYSTEM_CONFIG` loader with encrypted secrets | complete (`src/Config/SystemConfig.php`) |
| JSON API — bootstrap, search, nearest, SOS, alert polling | complete (`public/index.php`) |
| UC_11 auth — register, login, logout with bearer tokens | complete |
| Web portal — login, alert board, alert detail, dispatch, AED registry, audit trail, settings | complete (`src/Portal/`) |
| Map — AED network + open SOS positions, board and alert detail | complete (Leaflet vendored, tiles from `SYSTEM_CONFIG`) |
| AED sync job driven by `SYSTEM_CONFIG` | complete (`bin/aed-sync.php`) |
| Deployment templates — vhost, systemd units, backup | complete (`deploy/`) |
| Automated verification — 36 end-to-end checks, WCAG audit | complete (`tools/`) |
| **Android client** | **not started** — see "Not built yet" |

## API

All under one front controller. Errors share a stable envelope:
`{"error":{"code":"...","message":"..."}}` so the client branches on
`code`, never on English text.

| Method | Path | Use case |
|---|---|---|
| `GET` | `/api/bootstrap` | Public settings for the app (`is_public = 1`, never a `SECRET`) |
| `POST` | `/api/auth/register` | UC_11 — register a public user, returns a token |
| `POST` | `/api/auth/login` | UC_11 — trade credentials for a token |
| `POST` | `/api/auth/logout` | Revoke the presented token |
| `GET` | `/api/aed/search?lat=&lng=&q=` | UC_01 — keyword + proximity search |
| `GET` | `/api/aed/nearest?lat=&lng=&limit=` | UC_03 — proximity without creating an alert |
| `POST` | `/api/alerts` | UC_02 / UC_10 — SOS; works for a guest with only a phone number |
| `GET` | `/api/alerts/{id}` | UC_04 — poll status and dispatch state |

## Portal

| Path | Use case | Roles |
|---|---|---|
| `/portal/login`, `/portal/logout` | UC_11 | anyone / signed in |
| `/portal/alerts` | UC_06 live board, scoped to your hospital | STAFF, ADMIN |
| `/portal/alerts/{id}` | alert detail + dispatch history | STAFF, ADMIN |
| `POST /portal/alerts/{id}/dispatch` | UC_07 record a dispatch | STAFF, ADMIN |
| `/portal/aed` | UC_08 registry; status changes | read: STAFF; write: ADMIN |
| `/portal/aed/new` | UC_08 create a unit | ADMIN |
| `/portal/aed/{id}/edit` | UC_08 edit name, floor, coordinates, status | ADMIN |
| `POST /portal/aed/{id}/retire` · `/restore` | UC_08 soft retire / restore a unit | ADMIN |
| `/portal/users` | **UC_09** user directory across all roles, searchable | ADMIN |
| `/portal/users/new` · `/portal/users/{id}/edit` | UC_09 create / edit an account | ADMIN |
| `POST /portal/users/{id}/status` · `/password` | UC_09 suspend·reactivate · reset password | ADMIN |
| `/portal/audit` | UC_09 append-only trail | ADMIN |
| `/portal/settings` | edit `SYSTEM_CONFIG` | ADMIN |

## Design decisions worth knowing

- **The SOS path commits before it looks anything up.** `AlertService`
  inserts and commits the alert, then resolves the nearest AED on a
  best-effort basis. A slow or broken proximity lookup can degrade the
  response; it cannot lose an emergency.
- **Proximity is server-side.** The database computes distance; the
  client renders it. An iOS client would inherit identical results with
  no server change.
- **Configuration is data, not code.** No URL, key, timeout or toggle is
  hardcoded; secrets are AES-free libsodium secretbox with a per-key HKDF
  binding, and the key file never enters the database.
- **The audit trail is append-only at the privilege layer**, not by
  convention: the app account has no `UPDATE` or `DELETE` on
  `AUDIT_TRAIL`, and triggers reject both even for a database
  administrator. This is verified, not asserted — see
  `docs/IMPLEMENTATION_NOTES.md`.
- **Staff are scoped by hospital in SQL**, not by filtering rows in a
  template after fetching them.

## Quick start (Windows / Laragon)

```powershell
# 1. Database   (or one file: db/dump/aedfinder-startup.sql = schema + seed)
mariadb -u root -p < db/schema.sql
mariadb -u root -p < db/grants.sql     # edit the password first
mariadb -u root -p < db/seed.sql

# 2. Local config
copy config\dev.example.php config\dev.php
copy config\db.example.php  config\db.php    # then set the password
php tools\gen_config_key.php config\config.key

# 3. Demo passwords (development only)
php tools\dev_seed_passwords.php

# 4. Serve
php -S 127.0.0.1:8080 -t public tools\dev-router.php
```

Then open <http://127.0.0.1:8080/portal/login> and sign in as
`admin@aedfinder.local` / `Admin#2026`.

Full detail, including the `sodium` extension requirement, is in
[`docs/DEV_SETUP.md`](docs/DEV_SETUP.md).

## Verification

```powershell
php tools\smoke-test.php            # 36 end-to-end checks, API + portal
php tools\contrast-check.php        # WCAG AA audit of the portal palette
php bin\aed-sync.php --force        # exercise the sync job
```

The smoke test mutates data (it creates users and alerts, and records a
dispatch), so point it at the development database.

## Layout

```
public/           document root — front controller, .htaccess, assets
src/
  Auth/           bearer-token issuing and verification
  Config/         SYSTEM_CONFIG loader, encryption, Settings catalogue
  Http/           request parsing (JSON and form bodies), JSON responses
  Portal/         session, auth, authorisation, router, views
  Repository/     SQL for alerts, AEDs, users, audit
  Service/        SOS path, API auth, AED sync
  Support/        PDO factory, validation errors, timezone rendering
db/               schema, grants, seed
bin/              sync job (CLI)
deploy/           Apache vhost, systemd units, backup script
tools/            key generation, dev passwords, smoke test, contrast audit
config/           local overrides — gitignored except the examples
```

## Not built yet

- **Android client.** The API contract above is finished and tested; the
  app is the remaining work. BUILD_PLAN §6 specifies a `LocationManager`
  implementation (no Play Services), an `ExecutorService` for I/O, and a
  manual-location fallback built first so a failed GPS fix cannot kill the
  demo.
- **Cloudflare Tunnel and edge TLS.** `deploy/` covers Apache and systemd;
  the tunnel, DNS and Origin CA steps are host actions in BUILD_PLAN §5.
- **Password reset.** Deliberately out of scope: staff accounts are
  provisioned by an administrator.
