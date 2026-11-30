#!/usr/bin/env bash
#
# /usr/local/bin/aedfinder-backup.sh
#
# Nightly logical backup, then a copy off the machine. BUILD_PLAN §5 step
# 12 asks for three things: a dump that does not lock the tables, a copy
# that leaves the host, and one deliberate restore that is recorded.
#
#   systemd timer: aedfinder-backup.timer (03:15 daily)
#
# The config key file is backed up SEPARATELY (see the note at the end).
# Putting it in the same archive would defeat the whole point of keeping
# the key out of the database.

set -euo pipefail

BACKUP_DIR="/var/backups/aedfinder"
RETENTION_DAYS=14
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
ARCHIVE="${BACKUP_DIR}/aedfinder-${STAMP}.sql.gz"

install -d -m 0750 -o www-data -g www-data "$BACKUP_DIR"

# --single-transaction: a consistent snapshot of InnoDB without locking
# alert inserts, so a backup never delays an SOS.
mysqldump \
    --single-transaction \
    --quick \
    --default-character-set=utf8mb4 \
    --user=aed_backup \
    --password="$(cat /etc/aedfinder/backup.pass)" \
    --host=127.0.0.1 \
    aedfinder | gzip -9 > "$ARCHIVE"

chown www-data:www-data "$ARCHIVE"
chmod 0640 "$ARCHIVE"

# Verify the dump is readable gzip, not a 20-byte error page.
gzip -t "$ARCHIVE"

# Off the machine. rclone remote configured once by hand; if it is not
# configured the local copy still exists and this step only warns.
if command -v rclone >/dev/null 2>&1; then
    rclone copy "$ARCHIVE" "aedfinder-backups:" --quiet || \
        logger -t aedfinder-backup "rclone copy failed; local archive kept"
fi

# Retention.
find "$BACKUP_DIR" -name 'aedfinder-*.sql.gz' -mtime "+${RETENTION_DAYS}" -delete

logger -t aedfinder-backup "backup written: $ARCHIVE"

# ---------------------------------------------------------------------
# RESTORE — run once, on purpose, and record the command and its output:
#
#   gunzip -c /var/backups/aedfinder/aedfinder-<stamp>.sql.gz \
#     | mariadb -u root -p aedfinder_restore_test
#   mariadb -u root -p aedfinder_restore_test -e 'SELECT COUNT(*) FROM EMERGENCY_ALERT;'
#
# The config key is NOT in this archive. Back it up separately:
#   install -m 0600 /etc/aedfinder/config.key /root/offline/config.key
# Losing it means re-entering every SECRET value in SYSTEM_CONFIG; it
# does not mean losing data.
# ---------------------------------------------------------------------
