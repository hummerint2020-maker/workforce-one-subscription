#!/usr/bin/env bash
# Workforce One HQ: restore a backup made by hq_backup.sh into an ISOLATED copy and check it (Phase 9.1). Run as root:
#
#   sudo bash tools/backup/hq_restore.sh --archive hq-20270101-020000.tar.age --identity /media/usb/hq-backup.key \
#        --wp /home/hq/htdocs/hq.example.com
#
# It never touches the live HQ: the copy gets its own database (hqchk_<date>) and database user, its own wp-config.php
# in a folder in memory, no cron, no outgoing HTTP and no email; only WordPress's and HQ's code is shared, read only.
# It then runs hq_verify.php (same companies, subscriptions, invoices, payments, licences, jobs and audit trail as at
# backup time; migrations current; money rules; the signing key matches and signs), prints RESTORE CHECK PASSED or
# FAILED, and removes the copy, its database and the decrypted files whatever the result.
#
# --mysql-defaults FILE: a MySQL client file with an account that may create databases and users (default: the
# root account of the mysql command, as on most servers; on CloudPanel see the runbook). --grant-host HOST (repeatable):
# where the check's database user may connect from (default localhost and 127.0.0.1).
# The check copy connects to the same database server as the saved wp-config.php (its DB_HOST).
# Restoring over the live HQ after a disaster is not done by this script: follow docs/runbooks/hq-backup-restore.md.
set -euo pipefail

ARCHIVE='' IDENTITY='' WP='' DEFAULTS='' GRANT_HOSTS=()
while [[ $# -gt 0 ]]; do
  case "$1" in
    --archive) ARCHIVE=$2; shift 2;;
    --identity) IDENTITY=$2; shift 2;;
    --wp) WP=$2; shift 2;;
    --mysql-defaults) DEFAULTS=$2; shift 2;;
    --grant-host) GRANT_HOSTS+=("$2"); shift 2;;
    -h|--help) sed -n '2,/^set -e/{/^set -e/!p}' "$0"; exit 0;;
    *) echo "Unknown option: $1" >&2; exit 1;;
  esac
done

fail() { echo "FAIL $*" >&2; exit 1; }
[[ $EUID -eq 0 ]] || fail "run as root (sudo)."
[[ -f $ARCHIVE ]] || fail "--archive not found: ${ARCHIVE:-missing}"
[[ -f $IDENTITY ]] || fail "--identity (the age private key file) not found: ${IDENTITY:-missing}"
[[ -f $WP/wp-includes/version.php ]] || fail "--wp is not a WordPress folder: ${WP:-missing}"
command -v age >/dev/null || fail "age is not installed (apt-get install age)."
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MYSQL=(mysql); [[ -z $DEFAULTS ]] || MYSQL=(mysql --defaults-extra-file="$DEFAULTS")
"${MYSQL[@]}" -e 'SELECT 1' >/dev/null 2>&1 || fail "cannot reach MySQL as an admin (see --mysql-defaults)."

BASE=/dev/shm; [[ -d $BASE && -w $BASE ]] || BASE=/root
WORK=$(umask 077; mktemp -d "$BASE/wfohq-restore.XXXXXX")
STAMP=$(date -u +%Y%m%d%H%M%S)
DB="hqchk_$STAMP"
DBUSER="hqchk_$(head -c 4 /dev/urandom | od -An -tx1 | tr -d ' \n')"
DBPASS=$(head -c 24 /dev/urandom | base64 | tr -d '/+=\n')
[[ ${#GRANT_HOSTS[@]} -gt 0 ]] || GRANT_HOSTS=(localhost 127.0.0.1)
for h in "${GRANT_HOSTS[@]}"; do [[ $h =~ ^[A-Za-z0-9.%:_-]+$ ]] || fail "bad --grant-host: $h"; done
CREATED=0
cleanup() {
  if [[ $CREATED -eq 1 ]]; then
    local sql="DROP DATABASE IF EXISTS \`$DB\`;"
    for h in "${GRANT_HOSTS[@]}"; do sql+=" DROP USER IF EXISTS '$DBUSER'@'$h';"; done
    "${MYSQL[@]}" -e "$sql" 2>/dev/null || echo "Warning: drop the database $DB and the user $DBUSER by hand."
  fi
  if command -v shred >/dev/null; then find "$WORK" -type f ! -type l -exec shred -u {} + 2>/dev/null || true; fi
  rm -rf "$WORK"
}
trap cleanup EXIT

# 1. Decrypt and check every part against the manifest.
( umask 077; mkdir "$WORK/parts" && set -o pipefail && age -d -i "$IDENTITY" "$ARCHIVE" | tar -C "$WORK/parts" -xf - ) || fail "the archive could not be decrypted with this key."
python3 -I - "$WORK/parts" <<'PY' || fail "a part of the archive does not match its manifest."
import hashlib, json, os, sys
parts = sys.argv[1]
m = json.load(open(os.path.join(parts, 'manifest.json')))
for name, digest in m['sha256'].items():
    if os.path.basename(name) != name or hashlib.sha256(open(os.path.join(parts, name), 'rb').read()).hexdigest() != digest:
        sys.exit(1)
PY
gzip -t "$WORK/parts/database.sql.gz" && [[ $(zcat "$WORK/parts/database.sql.gz" | tail -n 1) == *'Dump completed'* ]] || fail "the database copy in the archive is not whole."
echo "PASS archive decrypted, every part matches its manifest"

# 2. A database of its own, with a user of its own.
PREFIX=$(sed -n "s/^[[:space:]]*\$table_prefix[[:space:]]*=[[:space:]]*['\"]\([A-Za-z0-9_]*\)['\"].*/\1/p" "$WORK/parts/wp-config.php" | head -n 1)
[[ $PREFIX =~ ^[A-Za-z0-9_]+$ ]] || fail "the table prefix could not be read from the saved wp-config.php."
DBHOST=$(sed -n "s/^[[:space:]]*define([[:space:]]*['\"]DB_HOST['\"][[:space:]]*,[[:space:]]*['\"]\([^'\"]*\)['\"].*/\1/p" "$WORK/parts/wp-config.php" | head -n 1)
[[ $DBHOST =~ ^[A-Za-z0-9.:_/-]+$ ]] || DBHOST=localhost
CREATED=1
SQL="CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4;"
for h in "${GRANT_HOSTS[@]}"; do SQL+=" CREATE USER '$DBUSER'@'$h' IDENTIFIED BY '$DBPASS'; GRANT ALL ON \`$DB\`.* TO '$DBUSER'@'$h';"; done
"${MYSQL[@]}" -e "$SQL" || fail "the check database could not be made."
zcat "$WORK/parts/database.sql.gz" | "${MYSQL[@]}" "$DB" || fail "the database could not be loaded into $DB."
echo "PASS database loaded into $DB"

# 3. A WordPress of its own: HQ's code through links, its own wp-config.php, nothing that reaches out.
mkdir "$WORK/site" "$WORK/mu" "$WORK/key"
for entry in "$WP"/* "$WP"/.[!.]*; do
  [[ -e $entry ]] || continue
  [[ $(basename "$entry") == wp-config.php ]] && continue
  ln -s "$(realpath "$entry")" "$WORK/site/$(basename "$entry")"
done
install -m 400 "$WORK/parts/signing.key" "$WORK/key/signing.key"
cat > "$WORK/mu/restore-guard.php" <<'PHP'
<?php
// The restore check copy: no email, no outgoing HTTP, no scheduled jobs, nothing served.
add_filter('pre_wp_mail', '__return_false', 0);
add_filter('pre_http_request', static function () { return new WP_Error('restore_check', 'No outgoing HTTP from the restore check.'); }, 0);
add_filter('rest_authentication_errors', static function () { return new WP_Error('restore_check', 'Restore check copy.', ['status' => 503]); }, 0);
PHP
CONTENT=$(realpath "$WP/wp-content")
SALT=$(head -c 32 /dev/urandom | base64 | tr -d '/+=\n')
cat > "$WORK/site/wp-config.php" <<PHP
<?php
define('DB_NAME', '$DB');
define('DB_USER', '$DBUSER');
define('DB_PASSWORD', '$DBPASS');
define('DB_HOST', '$DBHOST');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
\$table_prefix = '$PREFIX';
define('AUTH_KEY', '$SALT');
define('WP_ENVIRONMENT_TYPE', 'local');
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('WP_CONTENT_DIR', '$CONTENT');
define('WPMU_PLUGIN_DIR', '$WORK/mu');
define('WFOHQ_SIGNING_KEY_FILE', '$WORK/key/signing.key');
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
require_once ABSPATH . 'wp-settings.php';
PHP
chmod 600 "$WORK/site/wp-config.php"

# 4. The check.
set +e
WP_CLI_CONFIG_PATH=/dev/null wp --allow-root --path="$WORK/site" --skip-themes --skip-packages eval-file "$HERE/hq_verify.php" "$WORK/parts/snapshot.json"
RESULT=$?
set -e
[[ $RESULT -eq 0 ]] || { echo "The copy is removed. Keep this output and send it to me." >&2; exit 1; }
