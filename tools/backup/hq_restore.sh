#!/usr/bin/env bash
# Workforce One HQ: restore a backup made by hq_backup.sh into an ISOLATED copy and check it (Phase 9.1). Run as root:
#
#   sudo bash tools/backup/hq_restore.sh --archive hq-20270101-020000.tar.age --identity /root/restore.key \
#        --wp /home/hq/htdocs/hq.example.com --mysql-defaults /root/.hq-restore.cnf
#
# It never touches the live HQ. The copy gets its own database (hqchk_<date>) and database user, its own wp-config.php
# and its own wp-content in a folder in memory, with only the wfo-hq plugin (no other plugins, no drop-ins, no object
# cache), no migrations, no cron, no outgoing HTTP and no email. Nothing of the copy runs as root: the database is
# loaded and the check runs as the HQ site's own user, with the check's own database login only.
# It then runs hq_verify.php (every HQ table as at backup time; migrations; money rules; the signing key matches and
# signs), prints RESTORE CHECK PASSED or FAILED, and removes the copy, its database and the decrypted files.
#
# --mysql-defaults FILE: a MySQL client file with an account that may create databases and users (default: the root
# account of the mysql command). --grant-host HOST (repeatable): where the check's database user may connect from
# (default localhost and 127.0.0.1). The copy connects to the database server named by the saved wp-config.php.
# Restoring over the live HQ after a disaster is not done by this script: see docs/runbooks/hq-backup-restore.md.
set -euo pipefail
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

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
PLUGIN=$(realpath "$WP/wp-content/plugins/wfo-hq" 2>/dev/null || true)
[[ -n $PLUGIN && -f $PLUGIN/wfo-hq.php ]] || fail "the wfo-hq plugin was not found in $WP/wp-content/plugins."
command -v age >/dev/null || fail "age is not installed (apt-get install age)."
command -v wp >/dev/null || fail "WP-CLI is not installed."
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
OWNER=$(stat -c %U "$WP")
MYSQL=(mysql); [[ -z $DEFAULTS ]] || MYSQL=(mysql --defaults-extra-file="$DEFAULTS")
"${MYSQL[@]}" -e 'SELECT 1' >/dev/null 2>&1 || fail "cannot reach MySQL as an admin (see --mysql-defaults)."
[[ ${#GRANT_HOSTS[@]} -gt 0 ]] || GRANT_HOSTS=(localhost 127.0.0.1)
for h in "${GRANT_HOSTS[@]}"; do [[ $h =~ ^[A-Za-z0-9.%:_-]+$ ]] || fail "bad --grant-host: $h"; done
as_owner() { if [[ $OWNER == root ]]; then "$@"; else sudo -u "$OWNER" -H -- "$@"; fi; }
ROOT_FLAG=(); [[ $OWNER != root ]] || ROOT_FLAG=(--allow-root)   # a site owned by root (tests only)

BASE=/dev/shm; [[ -d $BASE && -w $BASE ]] || BASE=/root
WORK=$(umask 077; mktemp -d "$BASE/wfohq-restore.XXXXXX")
STAMP=$(date -u +%Y%m%d%H%M%S)
DB="hqchk_$STAMP"
DBUSER="hqchk_$(head -c 4 /dev/urandom | od -An -tx1 | tr -d ' \n')"
DBPASS=$(head -c 24 /dev/urandom | base64 | tr -d '/+=\n')
CREATED=0
cleanup() {
  if [[ $CREATED -eq 1 ]]; then
    local sql="DROP DATABASE IF EXISTS \`$DB\`;"
    for h in "${GRANT_HOSTS[@]}"; do sql+=" DROP USER IF EXISTS '$DBUSER'@'$h';"; done
    printf '%s\n' "$sql" | "${MYSQL[@]}" 2>/dev/null || echo "Warning: drop the database $DB and the user $DBUSER by hand."
  fi
  if command -v shred >/dev/null; then find "$WORK" -type f -exec shred -u {} + 2>/dev/null || true; fi
  rm -rf "$WORK"
}
trap cleanup EXIT

# 1. Decrypt (as plain files only, owned by root) and check the parts against the manifest, exactly.
( umask 077; mkdir "$WORK/parts" && set -o pipefail && age -d -i "$IDENTITY" "$ARCHIVE" | tar -C "$WORK/parts" --no-same-owner --no-same-permissions -xf - ) \
  || fail "the archive could not be decrypted with this key."
python3 -I - "$WORK/parts" <<'PY' || fail "the archive's parts do not match its manifest."
import hashlib, json, os, sys
parts = sys.argv[1]
expected = {'database.sql.gz', 'snapshot.json', 'signing.key', 'wp-config.php', 'manifest.json'}
found = set()
for root, dirs, files in os.walk(parts):
    for name in dirs + files:
        path = os.path.join(root, name)
        rel = os.path.relpath(path, parts)
        if rel not in expected or os.path.islink(path) or not os.path.isfile(path):
            sys.exit(1)
        found.add(rel)
if found != expected:
    sys.exit(1)
m = json.load(open(os.path.join(parts, 'manifest.json')))
if set(m['sha256']) != expected - {'manifest.json'}:
    sys.exit(1)
for name, digest in m['sha256'].items():
    if hashlib.sha256(open(os.path.join(parts, name), 'rb').read()).hexdigest() != digest:
        sys.exit(1)
PY
gzip -t "$WORK/parts/database.sql.gz" && [[ $(zcat "$WORK/parts/database.sql.gz" | tail -n 1) == *'Dump completed'* ]] || fail "the database copy in the archive is not whole."
echo "PASS archive decrypted, its parts match the manifest exactly"

# 2. A database of its own, with a user of its own (the SQL goes on stdin, so the password is never in ps).
PREFIX=$(sed -n "s/^[[:space:]]*\$table_prefix[[:space:]]*=[[:space:]]*['\"]\([A-Za-z0-9_]*\)['\"].*/\1/p" "$WORK/parts/wp-config.php" | head -n 1)
[[ $PREFIX =~ ^[A-Za-z0-9_]+$ ]] || fail "the table prefix could not be read from the saved wp-config.php."
DBHOST=$(sed -n "s/^[[:space:]]*define([[:space:]]*['\"]DB_HOST['\"][[:space:]]*,[[:space:]]*['\"]\([^'\"]*\)['\"].*/\1/p" "$WORK/parts/wp-config.php" | head -n 1)
[[ $DBHOST =~ ^[A-Za-z0-9.:_/-]+$ ]] || DBHOST=localhost
CREATED=1
SQL="CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4;"
for h in "${GRANT_HOSTS[@]}"; do SQL+=" CREATE USER '$DBUSER'@'$h' IDENTIFIED BY '$DBPASS'; GRANT ALL ON \`$DB\`.* TO '$DBUSER'@'$h';"; done
printf '%s\n' "$SQL" | "${MYSQL[@]}" || fail "the check database could not be made."

# The copy's own folder, readable by the site user only: its wp-config.php, wp-content, key, login and snapshot.
COPY="$WORK/copy"
mkdir -p "$COPY/site" "$COPY/content/plugins" "$COPY/content/mu-plugins" "$COPY/content/uploads" "$COPY/key"
chmod 711 "$WORK"   # the site user may pass through to its own folder, not list or read the decrypted parts
HOST_PART=${DBHOST%%:*}; PORT_PART=''; SOCKET_PART=''
if [[ $DBHOST == *:/* ]]; then SOCKET_PART=${DBHOST#*:}; elif [[ $DBHOST == *:* && ${DBHOST##*:} =~ ^[0-9]+$ ]]; then PORT_PART=${DBHOST##*:}; fi
{ echo '[client]'; echo "user=$DBUSER"; echo "password=$DBPASS"; echo "host=$HOST_PART"
  [[ -z $PORT_PART ]] || echo "port=$PORT_PART"; [[ -z $SOCKET_PART ]] || echo "socket=$SOCKET_PART"; } > "$COPY/my.cnf"
cp "$WORK/parts/snapshot.json" "$COPY/snapshot.json"
cp "$WORK/parts/signing.key" "$COPY/key/signing.key"
chown -R "$OWNER" "$COPY"; chmod 700 "$COPY"; chmod 600 "$COPY/my.cnf" "$COPY/snapshot.json"; chmod 400 "$COPY/key/signing.key"

# 3. Load the dump as the site user, with the check's database login only (DEFINER lines removed; the client cannot
#    reach any other database, and a shell escape in the dump would only run as the site user).
( set -o pipefail; zcat "$WORK/parts/database.sql.gz" | sed -E 's#/\*![0-9]+ DEFINER=[^*]*\*/##g; s#DEFINER=`[^`]*`@`[^`]*`##g' \
    | as_owner mysql --defaults-extra-file="$COPY/my.cnf" "$DB" ) || fail "the database could not be loaded into $DB."
echo "PASS database loaded into $DB"

# 4. The copy's WordPress: HQ's core through links, private wp-content with only wfo-hq, nothing that reaches out.
for entry in "$WP"/* "$WP"/.[!.]*; do
  [[ -e $entry ]] || continue
  case "$(basename "$entry")" in wp-config.php|wp-content) continue;; esac
  ln -s "$(realpath "$entry")" "$COPY/site/$(basename "$entry")"
done
ln -s "$PLUGIN" "$COPY/content/plugins/wfo-hq"
cat > "$COPY/content/mu-plugins/restore-guard.php" <<'PHP'
<?php
// The restore check copy: no email, no outgoing HTTP, no REST, and no migrations (the restored schema is checked as is).
add_filter('pre_wp_mail', '__return_false', 0);
add_filter('pre_http_request', static function () { return new WP_Error('restore_check', 'No outgoing HTTP from the restore check.'); }, 0);
add_filter('rest_authentication_errors', static function () { return new WP_Error('restore_check', 'Restore check copy.', ['status' => 503]); }, 0);
add_action('plugins_loaded', static function () {
    if (class_exists('\WfoHq\Plugin')) {
        remove_action('plugins_loaded', [\WfoHq\Plugin::instance(), 'maybeMigrate']);
    }
}, 0);
PHP
SALT=$(head -c 32 /dev/urandom | base64 | tr -d '/+=\n')
cat > "$COPY/site/wp-config.php" <<PHP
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
define('WP_CACHE', false);
define('WP_CONTENT_DIR', '$COPY/content');
define('WFOHQ_SIGNING_KEY_FILE', '$COPY/key/signing.key');
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
require_once ABSPATH . 'wp-settings.php';
PHP
chown -R -h "$OWNER" "$COPY/site" "$COPY/content"; chmod 600 "$COPY/site/wp-config.php"

# 5. The check, as the site user.
set +e
as_owner env WP_CLI_CONFIG_PATH=/dev/null wp "${ROOT_FLAG[@]}" --path="$COPY/site" --skip-themes --skip-packages \
  eval-file "$HERE/hq_verify.php" "$COPY/snapshot.json"
RESULT=$?
set -e
[[ $RESULT -eq 0 ]] || { echo "The copy is removed. Keep this output and send it to me." >&2; exit 1; }
