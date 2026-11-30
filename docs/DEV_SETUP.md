# Local development setup (Windows + Laragon)

The target is Debian 12; this document is how to run the same code on a
workstation. Nothing here is required on the server, and nothing here can
follow the code there: every local override lives in `config/dev.php`,
which does not exist on a deployed instance.

## 1. What the workstation already has

Detected on this machine:

| Component | Location | Version |
|---|---|---|
| PHP | `C:\laragon\bin\php\php-8.4.27-Win32-vs17-x64\php.exe` | 8.4.27 |
| MariaDB server | Windows service `MariaDB` | 11.4.13 |
| MariaDB client | `C:\Program Files\MariaDB 11.4\bin\mariadb.exe` | 11.4 |

The code is written for PHP 8.2 and also runs on 8.4. MariaDB 11.4
accepts the 10.11 schema unchanged.

**Laragon's bundled MySQL 8.0 client cannot talk to the MariaDB service**
— it fails with `Authentication plugin 'auth_gssapi_client' cannot be
loaded`. Use MariaDB's own client for every command below.

## 2. PHP requirements

- `pdo_mysql`, `mbstring`, `json`, `openssl`, `curl` — already enabled in Laragon.
- **`sodium`** — required to read and write `SECRET` configuration. It
  ships as `ext/php_sodium.dll` but is commented out by default.

Enable it in the active `php.ini` (the path reported by `php --ini`):

```ini
; C:\laragon\bin\php\php-8.4.27-Win32-vs17-x64\php.ini
extension=sodium
```

Verify:

```powershell
php -r "var_dump(extension_loaded('sodium'));"   # bool(true)
```

Without it, `/api/bootstrap` still works (it never touches a secret) but
any page that decrypts one fails with a message naming the extension.

## 3. Database

```powershell
$m = 'C:\Program Files\MariaDB 11.4\bin\mariadb.exe'

& $m -u root -p -e "CREATE DATABASE IF NOT EXISTS aedfinder"
& $m -u root -p --default-character-set=utf8mb4 -e "source db/schema.sql"
& $m -u root -p --default-character-set=utf8mb4 -e "source db/grants.sql"
& $m -u root -p --default-character-set=utf8mb4 -e "source db/seed.sql"
```

`db/dump/aedfinder-startup.sql` is the schema and the seed in one file, for a
machine that only needs the database:

```powershell
& $m -u root -p --default-character-set=utf8mb4 -e "source db/dump/aedfinder-startup.sql"
```

It is **fresh-database only**: it creates the tables and never drops them, so
importing it over an existing `aedfinder` stops at the first `CREATE TABLE`.
`db/grants.sql` stays a separate step — the application account and its
password are per-host and deliberately excluded from the dump, and so are the
demo password hashes (run `php tools/dev_seed_passwords.php` afterwards).

Two things matter here and both are easy to get wrong:

1. **`--default-character-set=utf8mb4` is not optional.** Piping the SQL
   through PowerShell without it double-encodes `·` and `©` into
   `Â·` and `Â©`. The schema is utf8mb4; the client must agree.
2. **Use `-e "source ..."` rather than `Get-Content | mariadb`.** The
   pipe re-encodes the file; `source` lets the client read it directly.

Create the application account by editing the password in
`db/grants.sql`, then running it the same way.

### Verify the least-privilege grant actually holds

This is the screenshot BUILD_PLAN §3 calls for, and it is the check that
proves the append-only claim rather than repeating it:

```powershell
& $m -u aed_app -p -h 127.0.0.1 aedfinder -e "UPDATE AUDIT_TRAIL SET action_details='x' WHERE audit_id=1;"
# ERROR 1142 (42000): UPDATE command denied to user 'aed_app'@'localhost'

& $m -u root -p aedfinder -e "UPDATE AUDIT_TRAIL SET action_details='x' WHERE audit_id=1;"
# ERROR 1644 (45000): AUDIT_TRAIL is append-only: UPDATE is not permitted.
```

The first proves the grant; the second proves a trigger stops even root.

## 4. Local configuration

```powershell
copy config\dev.example.php config\dev.php     # paths for the two files below
copy config\db.example.php  config\db.php      # then edit 'password'
php tools\gen_config_key.php config\config.key
```

`config/dev.php` is what makes the application read project-local files
instead of `/etc/aedfinder/*`. `src/bootstrap.php` ignores it when it is
absent, so the same code takes the production paths on the server.

> **`chmod 0600` does not work on Windows.** PHP reports `0666` for every
> file there, so `SystemConfig` enforces the mode check only on POSIX
> systems — and instead enforces a portable rule on every platform: the
> key file must not live under the document root. The 0600 requirement is
> real and is checked on Debian.

## 5. Demo accounts

`db/seed.sql` leaves `password_hash` NULL on purpose, so no known
credential ships in the schema. Set development passwords with:

```powershell
php tools\dev_seed_passwords.php
```

| Account | Password | Role |
|---|---|---|
| `admin@aedfinder.local` | `Admin#2026` | ADMIN — everything |
| `staff@aedfinder.local` | `Staff#2026` | STAFF — UUM Health Centre only |
| `public@aedfinder.local` | `Public#2026` | PUBLIC — API only, refused by the portal |

The script refuses to run when `config/dev.php` is absent, so it cannot be
used against a deployed instance.

## 6. Run it

```powershell
php -S 127.0.0.1:8080 -t public tools\dev-router.php
```

- Portal: <http://127.0.0.1:8080/portal/login>
- API: <http://127.0.0.1:8080/api/bootstrap>

`tools/dev-router.php` serves real files from `public/` and sends
everything else to the front controller — the same behaviour as the
`RewriteCond` rules in `public/.htaccess`.

To use Apache instead (closer to the target), point a vhost's
`DocumentRoot` at `public/`, enable `mod_rewrite`, and allow
`.htaccess` overrides. `deploy/apache/aedfinder.conf` is the production
version.

## 7. Verify

```powershell
php tools\smoke-test.php           # 36 checks across API and portal
php tools\contrast-check.php       # WCAG AA palette audit
php bin\aed-sync.php --force       # sync job against the local fixture
```

To exercise the sync job without an upstream, point it at the bundled
fixture:

```sql
UPDATE SYSTEM_CONFIG SET config_value='true'   WHERE config_key='aed.external.enabled';
UPDATE SYSTEM_CONFIG SET config_value='HYBRID' WHERE config_key='aed.source_mode';
UPDATE SYSTEM_CONFIG SET config_value='file:///C:/laragon/www/aedfinder/tools/fixtures'
                                               WHERE config_key='aed.external.base_url';
UPDATE SYSTEM_CONFIG SET config_value='/aed-upstream.json'
                                               WHERE config_key='aed.external.path';
```

Rows arrive with `source = 'EXTERNAL_API'`; running it twice upserts
rather than duplicating. Restore the seed values afterwards
(`enabled=false`, `source_mode=HYBRID`, empty `base_url`) so the demo
starts from a clean registry.

## 8. Troubleshooting

| Symptom | Cause |
|---|---|
| `Access denied for user 'aed_app'@'localhost'` | The grant was created for `127.0.0.1` only. MariaDB reverse-resolves loopback to `localhost`; either create both identities (as `db/grants.sql` does) or set `skip-name-resolve=1`. |
| Every file reports mode `0666` | Expected on Windows; see §4. |
| `The sodium extension is required…` | Follow §2 and restart the shell. |
| `Â·` in seeded text | Seeded without `--default-character-set=utf8mb4`; re-run §3. |
| Portal redirects to `/portal//portal/alerts` | Only affects the built-in server if `SCRIPT_NAME` handling is changed; `public/index.php` guards against it. |
| `PHP error_log` | `C:\laragon\tmp\php_errors.log` |
