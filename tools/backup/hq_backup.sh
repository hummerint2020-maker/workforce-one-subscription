#!/usr/bin/env bash
# Workforce One HQ: one encrypted backup of everything HQ needs to come back (Phase 9.1). Run as root, daily by cron:
#
#   sudo bash tools/backup/hq_backup.sh --wp /home/hq/htdocs/hq.example.com --recipient age1... [--remote b2:wfo-hq]
#
# What goes in, encrypted with age to the recipient (the public half; the private half is never on the server):
#   database.sql.gz   the whole HQ database (mysqldump through WP-CLI, checked to be whole)
#   signing.key       the licence signing key file (WFOHQ_SIGNING_KEY_FILE)
#   wp-config.php     database login and salts
#   snapshot.json     companies, subscriptions, invoices, payments, licences and jobs in a fixed form, for the restore check
#   manifest.json     the sha256 of each part, and HQ's database version
# The plain parts only exist in a 0700 folder in memory (/dev/shm) while the archive is made, and are wiped after.
# The archive is <out>/hq-<date>.tar.age (0600). --remote copies it with rclone. The newest --keep archives stay
# in <out> (default 14). --ping URL: called (GET) after a backup that finished, and URL/fail after one that failed,
# for a service such as healthchecks.io that emails you when a ping does not come. Prints PASS / FAIL lines; exits 1
# on any failure, and keeps no half archive.
set -euo pipefail
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin   # cron's own PATH has no /usr/local/bin (wp)

WP='' RECIPIENT='' OUT=/root/wfo-hq-backups REMOTE='' KEEP=14 PING=''
while [[ $# -gt 0 ]]; do
  case "$1" in
    --wp) WP=$2; shift 2;;
    --recipient) RECIPIENT=$2; shift 2;;
    --out) OUT=$2; shift 2;;
    --remote) REMOTE=$2; shift 2;;
    --keep) KEEP=$2; shift 2;;
    --ping) PING=$2; shift 2;;
    -h|--help) sed -n '2,/^set -e/{/^set -e/!p}' "$0"; exit 0;;
    *) echo "Unknown option: $1" >&2; exit 1;;
  esac
done

fail() { echo "FAIL $*" >&2; [[ -z $PING ]] || curl -fsS -m 10 --retry 2 "$PING/fail" >/dev/null 2>&1 || true; exit 1; }
[[ -z $PING || $PING =~ ^https://[A-Za-z0-9./_-]+$ ]] || { echo "FAIL --ping must be an https:// address." >&2; exit 1; }
[[ $EUID -eq 0 ]] || fail "run as root (sudo)."
[[ -f $WP/wp-config.php || -f $(dirname "$WP")/wp-config.php ]] || fail "--wp is not a WordPress folder: ${WP:-missing}"
[[ $RECIPIENT =~ ^age1[a-z0-9]{58}$ ]] || fail "--recipient must be an age public key (age1...)."
[[ $KEEP =~ ^[0-9]+$ && $KEEP -ge 1 ]] || fail "--keep must be a whole number above 0."
command -v age >/dev/null || fail "age is not installed (apt-get install age)."
command -v wp >/dev/null || fail "WP-CLI is not installed."
[[ -z $REMOTE ]] || command -v rclone >/dev/null || fail "rclone is not installed (needed for --remote)."
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
OWNER=$(stat -c %U "$WP")
ROOT_FLAG=(); [[ $OWNER != root ]] || ROOT_FLAG=(--allow-root)   # a site owned by root (not on CloudPanel)
wpq() { sudo -u "$OWNER" -H -- env WP_CLI_CONFIG_PATH=/dev/null wp "${ROOT_FLAG[@]}" --path="$WP" --quiet --skip-themes --skip-packages "$@"; }

BASE=/dev/shm; [[ -d $BASE && -w $BASE ]] || BASE=/root
WORK=$(umask 077; mktemp -d "$BASE/wfohq-backup.XXXXXX")
wipe() { if command -v shred >/dev/null; then find "$WORK" -type f -exec shred -u {} + 2>/dev/null || true; fi; rm -rf "$WORK"; }
trap wipe EXIT
PARTS="$WORK/parts"; ( umask 077; mkdir "$PARTS" )

# 1. The database and the business state, taken together: the state before and after the dump must be the same
#    (a payment recorded in between would make the restore check fail for nothing), else both are taken again.
# --no-tablespaces is needed by MySQL's mysqldump without the PROCESS privilege; MariaDB's dump does not know it.
dump() { ( set -o pipefail; umask 077; wpq db export - --single-transaction --quick --hex-blob --routines "$@" | gzip > "$PARTS/database.sql.gz" ); }
snapshot() { ( umask 077; wpq eval-file "$HERE/hq_snapshot.php" > "$1" ) && python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["format"]==1 and d["db_version"]>0' "$1"; }
SAME=0
for try in 1 2 3; do
  snapshot "$WORK/before.json" || fail "the snapshot could not be made."
  dump --no-tablespaces 2>/dev/null || dump || fail "the database could not be exported."
  gzip -t "$PARTS/database.sql.gz" && [[ $(zcat "$PARTS/database.sql.gz" | tail -n 1) == *'Dump completed'* ]] || fail "the database copy is not whole."
  snapshot "$PARTS/snapshot.json" || fail "the snapshot could not be made."
  if cmp -s "$WORK/before.json" "$PARTS/snapshot.json"; then SAME=1; break; fi
  sleep 20
done
[[ $SAME -eq 1 ]] || fail "HQ kept changing during the backup (3 tries); run it again at a quieter time."
echo "PASS database ($(du -h "$PARTS/database.sql.gz" | cut -f1)) and snapshot"

# 3. The signing key and wp-config.php.
# Both paths come from the site's own settings, so root checks what it copies: a small key file in HQ's format, and
# the wp-config.php of this WordPress folder (or the folder above it).
KEY_FILE=$(wpq config get WFOHQ_SIGNING_KEY_FILE 2>/dev/null || true)
[[ $KEY_FILE == /* && -f $KEY_FILE && ! -L $KEY_FILE ]] || fail "WFOHQ_SIGNING_KEY_FILE is not set or the file is missing."
[[ $(stat -c %s "$KEY_FILE") -lt 1024 ]] && grep -Eq '^wfohq-ed25519-v1 [A-Za-z0-9_-]{1,16} [A-Za-z0-9_-]{86}$' "$KEY_FILE" \
  || fail "the signing key file is not in HQ's format."
install -m 600 "$KEY_FILE" "$PARTS/signing.key"
CONFIG=''
for c in "$WP/wp-config.php" "$(dirname "$WP")/wp-config.php"; do [[ -f $c ]] && { CONFIG=$(realpath "$c"); break; }; done
[[ -n $CONFIG && -f $CONFIG && $(stat -c %s "$CONFIG") -lt 65536 ]] || fail "wp-config.php was not found next to WordPress."
install -m 600 "$CONFIG" "$PARTS/wp-config.php"
echo "PASS signing key and wp-config.php"

# 4. The manifest, then one archive encrypted to the recipient.
python3 -I - "$PARTS" "$KEY_FILE" <<'PY' || fail "the manifest could not be written."
import hashlib, json, os, sys
parts, key_file = sys.argv[1], sys.argv[2]
files = sorted(f for f in os.listdir(parts) if f != 'manifest.json')
snap = json.load(open(os.path.join(parts, 'snapshot.json')))
manifest = {'format': 1, 'db_version': snap['db_version'], 'signing_key_path': key_file,
            'sha256': {f: hashlib.sha256(open(os.path.join(parts, f), 'rb').read()).hexdigest() for f in files}}
with open(os.path.join(parts, 'manifest.json'), 'w') as fh:
    json.dump(manifest, fh, indent=1)
PY
install -d -m 700 "$OUT"
STAMP=$(date -u +%Y%m%d-%H%M%S)
ARCHIVE="$OUT/hq-$STAMP.tar.age"
( set -o pipefail; umask 077; tar -C "$PARTS" -cf - . | age -r "$RECIPIENT" -o "$ARCHIVE.part" ) || { rm -f "$ARCHIVE.part"; fail "the archive could not be encrypted."; }
mv "$ARCHIVE.part" "$ARCHIVE"
echo "PASS archive $ARCHIVE ($(du -h "$ARCHIVE" | cut -f1))"

# 5. The copy elsewhere, and the local ones to keep.
if [[ -n $REMOTE ]]; then
  rclone copy --no-traverse "$ARCHIVE" "$REMOTE" || fail "the copy to $REMOTE failed (the local archive is kept)."
  echo "PASS copied to $REMOTE"
fi
find "$OUT" -maxdepth 1 -name 'hq-*.tar.age' -type f -printf '%T@ %p\n' | sort -rn | tail -n +$((KEEP + 1)) | cut -d' ' -f2- | xargs -r rm -f --
[[ -z $PING ]] || curl -fsS -m 10 --retry 2 "$PING" >/dev/null 2>&1 || echo "Warning: the ping to $PING did not go."
echo "BACKUP DONE"
