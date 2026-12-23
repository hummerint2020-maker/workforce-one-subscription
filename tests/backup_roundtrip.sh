#!/usr/bin/env bash
# Phase 9.1 in CI: back up the test HQ, restore it into an isolated copy and check it; a changed archive and a wrong
# key must fail; no secret is readable in the archive or in what the scripts print; nothing is left behind.
#   sudo -E bash tests/backup_roundtrip.sh <wordpress folder> [restore options such as --mysql-defaults FILE --grant-host %]
set -uo pipefail
WP=$1; shift
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
checks=0 failed=0
check() { checks=$((checks + 1)); if eval "$2"; then echo "  ok   $1"; else echo "  FAIL $1"; failed=$((failed + 1)); fi; }

echo "backup round trip"
age-keygen -o "$T/id.key" 2> "$T/pub.txt"
PUB=$(grep -o 'age1[a-z0-9]*' "$T/pub.txt")
age-keygen -o "$T/other.key" 2>/dev/null

bash "$HERE/tools/backup/hq_backup.sh" --wp "$WP" --recipient "$PUB" --out "$T/out" > "$T/backup.log" 2>&1
check 'the backup finishes' 'grep -q "BACKUP DONE" "$T/backup.log"'
ARCHIVE=$(ls "$T"/out/hq-*.tar.age 2>/dev/null | head -n 1)
check 'one archive, mode 600' '[[ -n $ARCHIVE && $(stat -c %a "$ARCHIVE") == 600 ]]'

bash "$HERE/tools/backup/hq_restore.sh" --archive "$ARCHIVE" --identity "$T/id.key" --wp "$WP" "$@" > "$T/restore.log" 2>&1
check 'the restore check passes' 'grep -q "RESTORE CHECK PASSED" "$T/restore.log"'
check 'with the same payments and audit trail' 'grep -q "PASS same payments" "$T/restore.log" && grep -q "PASS same audit" "$T/restore.log"'
check 'the restored key signs' 'grep -q "PASS it signs" "$T/restore.log"'

bash "$HERE/tools/backup/hq_restore.sh" --archive "$ARCHIVE" --identity "$T/other.key" --wp "$WP" "$@" > "$T/wrongkey.log" 2>&1
check 'another key cannot open the archive' '! grep -q "RESTORE CHECK PASSED" "$T/wrongkey.log" && grep -q "could not be decrypted" "$T/wrongkey.log"'

# A changed archive: one payment amount edited in the saved state, the manifest made to match, encrypted again.
mkdir "$T/x"; age -d -i "$T/id.key" "$ARCHIVE" | tar -C "$T/x" -xf -
python3 -I - "$T/x" <<'PY'
import hashlib, json, os, sys
d = sys.argv[1]
snap = json.load(open(os.path.join(d, 'snapshot.json')))
if snap['payments']:
    snap['payments'][0]['amount_minor'] = str(int(snap['payments'][0]['amount_minor']) + 1)
else:
    snap['payments'].append({'id': '1'})
json.dump(snap, open(os.path.join(d, 'snapshot.json'), 'w'))
m = json.load(open(os.path.join(d, 'manifest.json')))
m['sha256']['snapshot.json'] = hashlib.sha256(open(os.path.join(d, 'snapshot.json'), 'rb').read()).hexdigest()
json.dump(m, open(os.path.join(d, 'manifest.json'), 'w'))
PY
tar -C "$T/x" -cf - . | age -r "$PUB" -o "$T/changed.tar.age"
bash "$HERE/tools/backup/hq_restore.sh" --archive "$T/changed.tar.age" --identity "$T/id.key" --wp "$WP" "$@" > "$T/changed.log" 2>&1
check 'a changed payment is caught' 'grep -q "FAIL same payments" "$T/changed.log" && grep -q "RESTORE CHECK FAILED" "$T/changed.log"'

# A part swapped without fixing the manifest.
echo tampered >> "$T/x/database.sql.gz"; python3 -I -c 'import json,sys; m=json.load(open(sys.argv[1])); json.dump(m, open(sys.argv[1],"w"))' "$T/x/manifest.json"
tar -C "$T/x" -cf - . | age -r "$PUB" -o "$T/swapped.tar.age"
bash "$HERE/tools/backup/hq_restore.sh" --archive "$T/swapped.tar.age" --identity "$T/id.key" --wp "$WP" "$@" > "$T/swapped.log" 2>&1
check 'a swapped part is caught by the manifest' 'grep -q "do not match its manifest" "$T/swapped.log"'

# An extra file in the archive (for example a link to a system file) is refused.
mkdir "$T/y"; age -d -i "$T/id.key" "$ARCHIVE" | tar -C "$T/y" -xf -; ln -s /etc/passwd "$T/y/extra"
tar -C "$T/y" -cf - . | age -r "$PUB" -o "$T/extra.tar.age"
bash "$HERE/tools/backup/hq_restore.sh" --archive "$T/extra.tar.age" --identity "$T/id.key" --wp "$WP" "$@" > "$T/extra.log" 2>&1
check 'an extra member in the archive is refused' 'grep -q "do not match its manifest" "$T/extra.log"'

# No secret in the clear: the signing key's secret, the salts, in the archive or the logs.
KEY_FILE=$(wp --allow-root --path="$WP" config get WFOHQ_SIGNING_KEY_FILE 2>/dev/null)
SECRET=$(awk '{print $3}' "$KEY_FILE")
SALT=$(wp --allow-root --path="$WP" config get AUTH_KEY 2>/dev/null || true)
check 'the signing secret is not in the archive or the logs' '[[ -n $SECRET ]] && ! grep -qF -- "$SECRET" "$ARCHIVE" "$T"/*.log'
check 'the salts are not in the archive or the logs' '[[ -z $SALT ]] || ! grep -qF -- "$SALT" "$ARCHIVE" "$T"/*.log'
check 'no decrypted files are left in memory' '! ls /dev/shm/wfohq-* >/dev/null 2>&1'
MYSQL=(mysql); args=("$@"); for i in "${!args[@]}"; do [[ ${args[$i]} == --mysql-defaults ]] && MYSQL=(mysql --defaults-extra-file="${args[$((i + 1))]}"); done
LEFT=$("${MYSQL[@]}" -N -e "SHOW DATABASES LIKE 'hqchk%'") || LEFT='mysql failed'
check 'no check database is left' '[[ -z $LEFT ]]'

if [[ $failed -gt 0 ]]; then for f in "$T"/*.log; do echo "--- $f"; tail -n 30 "$f"; done; fi
echo "$checks checks, $failed failed"
exit $(( failed > 0 ))
