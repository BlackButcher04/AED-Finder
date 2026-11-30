# Deployment artefacts

Files here are templates for the Debian 12 target described in
`docs/BUILD_PLAN.md §5`. They are not used by local development; on
Windows the PHP built-in server and `tools/dev-router.php` stand in for
Apache.

| File | Goes to | Purpose |
|---|---|---|
| `apache/aedfinder.conf` | `/etc/apache2/sites-available/aedfinder.conf` | Loopback vhost on `127.0.0.1:8080`, php-fpm socket, denies URL access to `config/`, `src/`, `db/` |
| `systemd/aed-sync.service` | `/etc/systemd/system/aed-sync.service` | Oneshot unit running `bin/aed-sync.php` as `www-data` |
| `systemd/aed-sync.timer` | `/etc/systemd/system/aed-sync.timer` | Fixed five-minute tick; the job itself honours `aed.external.sync_interval_min` |
| `backup/aedfinder-backup.sh` | `/usr/local/bin/aedfinder-backup.sh` | `mariadb-dump --single-transaction`, gzip, off-host copy, 14-day retention |

## Install order

```bash
sudo cp deploy/apache/aedfinder.conf /etc/apache2/sites-available/
sudo a2ensite aedfinder
sudo apache2ctl configtest && sudo systemctl reload apache2

sudo cp deploy/systemd/aed-sync.* /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now aed-sync.timer

sudo install -m 0755 deploy/backup/aedfinder-backup.sh /usr/local/bin/
```

## Why the timer and the setting disagree

systemd cannot read the database, so the timer fires on a fixed cadence.
`SYSTEM_CONFIG.aed.external.sync_interval_min` is what decides whether a
given tick actually contacts the upstream — `bin/aed-sync.php` compares
it against `aed.external.last_run_at` and exits 0 without a request when
the interval has not elapsed. `--force` bypasses that check for manual
runs. This keeps the setting meaningful instead of decorative.
