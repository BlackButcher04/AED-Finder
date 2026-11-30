# AEDFinder — server setup runbook (Debian 12)

This is the deployment procedure that was actually used, including the two
places where the generic build plan does not apply to this server: Apache
was already serving other sites, and PHP is handled per-vhost rather than
globally.

Follow it top to bottom. Every step ends with something to check; if a
check fails, stop at the troubleshooting table (§11) rather than
continuing.

---

## 0. Values used in this deployment

| Item | Value |
|---|---|
| Server (Tailscale) | `100.104.165.107` |
| Portal port | `50505` |
| Code path | `/var/www/aedfinder` |
| Runtime config | `/etc/aedfinder/` |
| Database | `aedfinder` on `127.0.0.1:3306` |
| DB account | `aed_app` |
| Release | tag `v1.0.0` |
| PHP | distro package; handler declared **inside the vhost** |

Commands below assume you are `root`. If you are not, prefix each with
`sudo`.

---

## 1. Read the server before changing it

A shared host must be inspected before it is edited. All of this is
read-only.

```bash
cat /etc/debian_version
apache2ctl -M | grep -E 'mpm_|php|proxy_fcgi|rewrite|headers|remoteip'
apache2ctl -S                                  # every vhost and its port
ls -l /etc/apache2/sites-enabled/
grep -rn '^Listen' /etc/apache2/ports.conf
ss -tulpn | grep -E ':(80|443|3306|50505)'
```

Record the answers. On this server they were:

- **`mpm_prefork`** was already active, and it must stay: switching to
  `mpm_event` breaks any vhost using `mod_php`. The build plan's event+FPM
  story is not enforceable on a host you share.
- **No global PHP handler.** `/etc/apache2/conf-enabled/` had no
  `php*-fpm.conf`, so each site declares its own `<FilesMatch>` handler.
  A vhost without one serves `.php` as **plain text**.
- `50505` was free.

---

## 2. Get the code

```bash
git clone https://github.com/BlackButcher04/AED-Finder.git /var/www/aedfinder
cd /var/www/aedfinder
git checkout v1.0.0
cat VERSION                     # 1.0.0
```

To update an existing deployment later:

```bash
cd /var/www/aedfinder && git fetch --tags && git checkout v1.0.x
```

---

## 3. Database

The startup dump is a single import: 11 tables, the `v_alert_board` view,
`sp_nearest_aed`, the audit triggers and seed data.

```bash
cd /var/www/aedfinder
mariadb < db/dump/aedfinder-startup.sql
mariadb -e "SHOW TABLES FROM aedfinder;"       # expect 11 tables
```

Then the least-privilege runtime account. **Change the password first** —
`db/grants.sql` ships with the development placeholder
`aed_local_dev_2026` in two places (lines 46–47).

```bash
PW=$(openssl rand -base64 24 | tr -d '/+=' | cut -c1-24); echo "$PW"
sed -i "s/aed_local_dev_2026/$PW/g" db/grants.sql
mariadb < db/grants.sql
mariadb -e "SHOW GRANTS FOR 'aed_app'@'127.0.0.1';"
```

Write `$PW` down; step 4 needs it.

> Why the grants file looks unusual: MySQL and MariaDB merge privileges
> additively, so `GRANT ... ON aedfinder.*` followed by
> `REVOKE ... ON aedfinder.AUDIT_TRAIL` does **not** remove the right. The
> file grants per table instead, gives `AUDIT_TRAIL` only `SELECT, INSERT`,
> and `schema.sql` §11 adds triggers that also stop a root-level `UPDATE`.

**Verify the append-only property** (this is report evidence):

```bash
mariadb -u aed_app -p -h 127.0.0.1 aedfinder \
  -e "UPDATE AUDIT_TRAIL SET action_details='x' WHERE audit_id=1;"
# ERROR 1142 (42000): UPDATE command denied ...

mariadb aedfinder -e "UPDATE AUDIT_TRAIL SET action_details='x' WHERE audit_id=1;"
# ERROR 1644 (45000): AUDIT_TRAIL is append-only: UPDATE is not permitted.
```

---

## 4. Runtime configuration (never in git)

Two files live outside the repository and outside the document root.

```bash
install -d -o www-data -g www-data -m 0750 /etc/aedfinder

# encryption key for SYSTEM_CONFIG secrets — must be created as www-data
runuser -u www-data -- php /var/www/aedfinder/tools/gen_config_key.php /etc/aedfinder/config.key

# database credentials
install -m 0600 -o www-data -g www-data \
  /var/www/aedfinder/config/db.example.php /etc/aedfinder/db.php
nano /etc/aedfinder/db.php         # user => aed_app, password => $PW from step 3
```

Check both, and that PHP can actually reach the database:

```bash
ls -l /etc/aedfinder/              # config.key 0600, db.php 0600, both www-data
runuser -u www-data -- php -r 'require "/var/www/aedfinder/src/bootstrap.php";
  AEDFinder\Support\Database::connect(); echo "DB OK\n";'
```

> `runuser -u www-data --` is required; plain `sudo -u` is easy to lose
> when pasting and produces the confusing `-bash: -u: command not found`.
> `install -d` must run as root — the directory is owned by `www-data`
> but created with root's umask.

---

## 5. Portal accounts

The seed deliberately leaves `password_hash` **NULL**, so no known
credential ships in the database. `tools/dev_seed_passwords.php` refuses to
run on a server (it requires `config/dev.php`), so set the three passwords
directly:

```bash
cd /var/www/aedfinder
php -r '
require "src/bootstrap.php";
$db = AEDFinder\Support\Database::connect();
$st = $db->prepare("UPDATE SYSTEM_USER SET password_hash = :h WHERE email = :e");
foreach (["admin@aedfinder.local"  => "Admin#2026",
          "staff@aedfinder.local"  => "Staff#2026",
          "public@aedfinder.local" => "Public#2026"] as $email => $pw) {
  $st->execute([":h" => password_hash($pw, PASSWORD_DEFAULT), ":e" => $email]);
  echo str_pad($email, 26), $st->rowCount() ? "updated" : "no such row", PHP_EOL;
}
'
```

Change the admin password to a real one before the demo. Until this step
runs, **every portal page redirects to login** and the smoke test fails 14
checks — all with the same cause.

---

## 6. Apache vhost

On this host, the minimum that works is a plain vhost: `AllowOverride All`
so `.htaccess` can route, plus **whatever PHP handler the other sites use**.

First discover that handler:

```bash
grep -rn -A3 'FilesMatch' /etc/apache2/sites-enabled/ | head -20
ls -1 /run/php/ 2>/dev/null
```

### 6a. Append the listener — do not replace the existing one

```bash
grep -q '^Listen 50505' /etc/apache2/ports.conf || \
  echo 'Listen 50505' >> /etc/apache2/ports.conf
grep -n '^Listen' /etc/apache2/ports.conf
```

Keep `Listen 80`. Replacing it takes every other site on the box offline.

### 6b. The vhost

```bash
nano /etc/apache2/sites-available/aedfinder.conf
```

```apache
<VirtualHost *:50505>
    ServerName aedfinder.local
    DocumentRoot /var/www/aedfinder/public

    <Directory /var/www/aedfinder/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    # PHP — copy the exact pattern the other vhosts use.
    # If they use php-fpm:
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/php8.2-fpm.sock|fcgi://localhost"
    </FilesMatch>

    ErrorLog  ${APACHE_LOG_DIR}/aedfinder-error.log
    CustomLog ${APACHE_LOG_DIR}/aedfinder-access.log combined
</VirtualHost>
```

`DocumentRoot` is **`public/`**, never `public/portal` — `/portal/login` is
a route handled by `public/index.php`, not a directory. Pointing at a
subfolder returns 404 for both the portal and `/api/*`.

### 6c. Enable and start

```bash
a2ensite aedfinder
apache2ctl configtest          # MUST print "Syntax OK"
systemctl reload apache2
```

If `configtest` fails, **do not restart** — a failed restart stops the
service and takes your other sites down with it. Fix the line first.

---

## 7. Verify the deployment

```bash
curl -s http://127.0.0.1:50505/api/bootstrap | head -c 80; echo
curl -s -o /dev/null -w 'portal %{http_code}\n' http://127.0.0.1:50505/portal/login
```

Expected: the bootstrap JSON (`{"config":{"app.name":"AEDFinder"…`) and
`portal 200`. `GET /` returns 404 by design — the portal lives at
`/portal/login`.

Then the full acceptance suite:

```bash
cd /var/www/aedfinder
php tools/smoke-test.php http://127.0.0.1:50505
```

Expect **`43 passed, 0 failed`**. Keep that output; it is the testing
evidence for the report.

---

## 8. Reset to a clean demonstration state

The suite creates users, alerts and dispatches, and `AUDIT_TRAIL` is
append-only (the triggers refuse `DELETE`), so the only clean reset is a
drop and re-import:

```bash
cd /var/www/aedfinder
mariadb -e "DROP DATABASE IF EXISTS aedfinder;"
mariadb < db/dump/aedfinder-startup.sql
mariadb < db/grants.sql
# re-apply the passwords from §5 — the dump resets them to NULL

mariadb aedfinder -e "SELECT (SELECT COUNT(*) FROM SYSTEM_USER) users,
                             (SELECT COUNT(*) FROM AED_LOCATION) aeds,
                             (SELECT COUNT(*) FROM EMERGENCY_ALERT) alerts,
                             (SELECT COUNT(*) FROM AUDIT_TRAIL) audit;"
```

Expect **`3  6  6  6`**.

---

## 9. Optional — tighten the network position

Skip these and the system still runs; they are the difference between
"working" and "defensible in the report".

### 9a. Firewall

```bash
ufw default deny incoming
ufw default allow outgoing
ufw allow from 100.64.0.0/10 to any port 22 proto tcp      # Tailscale SSH
ufw allow from 100.64.0.0/10 to any port 50505 proto tcp   # temporary
ufw enable
ufw status verbose
```

### 9b. Bind the portal to loopback

`ss -tulpn | grep 50505` currently shows `*:50505` — reachable from the
whole LAN. Before the demo, move it to loopback and let `cloudflared` be
the only client:

```bash
sed -i 's#^Listen 50505$#Listen 127.0.0.1:50505#' /etc/apache2/ports.conf
sed -i 's#<VirtualHost \*:50505>#<VirtualHost 127.0.0.1:50505>#' \
  /etc/apache2/sites-available/aedfinder.conf
apache2ctl configtest && systemctl reload apache2
ss -tulpn | grep 50505        # must read 127.0.0.1:50505
ufw delete allow from 100.64.0.0/10 to any port 50505 proto tcp
```

Keep browsing through an SSH tunnel:

```bash
ssh -L 50505:127.0.0.1:50505 debian@100.104.165.107
```

### 9c. Real client IPs (only once the tunnel exists)

Add to the vhost, then `a2enmod remoteip`:

```apache
    RemoteIPHeader CF-Connecting-IP
    RemoteIPInternalProxy 127.0.0.1
```

Without this every `AUDIT_TRAIL.ip_address` is `127.0.0.1`. The directive
is only valid when `mod_remoteip` is loaded — otherwise `configtest` fails
with `Invalid command 'RemoteIPHeader'`.

### 9d. Sync timer and backups

```bash
cp deploy/systemd/aed-sync.* /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now aed-sync.timer
systemctl list-timers aed-sync.timer

install -m 0755 deploy/backup/aedfinder-backup.sh /usr/local/bin/
# create /etc/aedfinder/backup.pass and a dedicated aed_backup user first
```

---

## 10. What the portal should look like

Sign in at `/portal/login` as `admin@aedfinder.local`:

| Page | What to see |
|---|---|
| Alert board | stats, map (AED + open SOS), dispatch queue, history |
| AED registry | 6 units, Edit / Retire per row |
| Users | 3 accounts, role and status badges |
| Audit trail | append-only rows, day grouping |
| Settings | one tab per config group |

---

## 11. Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| Browser shows PHP **source code** | no PHP handler for this vhost | add the `<FilesMatch>` block copied from a working vhost (§6b) |
| `-bash: -u: command not found` | pasted without `sudo` | use `runuser -u www-data -- …` |
| `AH00526: Invalid command 'RemoteIPHeader'` | `mod_remoteip` not loaded | `a2enmod remoteip`, or comment the two lines out |
| `configtest` fails, then `restart` fails | Apache stops before starting | fix the config, then `systemctl start apache2`; never restart on a broken config |
| Portal redirects to login in a loop | seed passwords are NULL | run §5 |
| Smoke test: 14 portal failures, all `302` | same cause as above | run §5 |
| `/` returns `{"error":{"code":"NOT_FOUND"…}}` | no route for `/` | use `/portal/login` |
| Portal and API both 404 | `DocumentRoot` points at `public/portal` | set it to `/var/www/aedfinder/public` |
| Every page 503 | `<FilesMatch>` names a socket that does not exist | `ls /run/php/`, fix the path or remove the block |
| Audit `ip_address` all `127.0.0.1` | `mod_remoteip` not configured | §9c |

---

## 12. Evidence checklist for the report

Capture once the deployment is stable:

```bash
ss -tulpn                       # 3306 and 50505 on 127.0.0.1 only
ufw status verbose
systemctl status apache2 --no-pager
systemctl status mariadb --no-pager
ls -l /etc/aedfinder/           # 0600 key and credentials
mariadb -e "SHOW GRANTS FOR 'aed_app'@'127.0.0.1';"
mariadb aedfinder -e "UPDATE AUDIT_TRAIL SET action_details='x' WHERE audit_id=1;"  # must fail
curl -sI https://<public-host>  # TLS, HSTS, server header
df -h; free -m
```

---

## 13. Rollback

```bash
a2dissite aedfinder && systemctl reload apache2
rm /etc/apache2/sites-available/aedfinder.conf
rm -rf /etc/aedfinder /var/www/aedfinder
mariadb -e "DROP DATABASE IF EXISTS aedfinder; DROP USER IF EXISTS 'aed_app'@'127.0.0.1';"
rm /etc/systemd/system/aed-sync.*; systemctl daemon-reload
```

The other sites on the host are untouched by all of the above, provided
`ports.conf` kept its original `Listen` lines and the MPM was never
switched.
