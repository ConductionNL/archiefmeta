#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Conduction B.V.
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# D2 acceptance: Nextcloud honours the lock the storage holds itself.
#   1. A deletion during a retention period or under legal hold is refused, on primary object
#      storage and on an S3 external mount, for a file, a folder and a rename; nothing is deleted.
#   2. A registered destruction decision deletes every version with the separate destruction account
#      (GOVERNANCE), and is refused in COMPLIANCE mode and under legal hold.
#
# Runs against a Nextcloud whose primary storage is the S3 bucket $PRIMARY_BUCKET and which has an
# S3 external mount $EXT_MOUNT on $EXT_BUCKET, both with Object Lock. Needs the aws CLI.
# Writes evidence (commands, statuses, messages, version listings, log lines) to $OUT/evidence.md.
set -uo pipefail

NC_URL="${NC_URL:-http://127.0.0.1:8080}"
NC_ROOT="${NC_ROOT:?set NC_ROOT}"
NC_USER="${NC_USER:-admin}"
NC_PASS="${NC_PASS:?set NC_PASS}"
S3_ENDPOINT="${S3_ENDPOINT:-http://127.0.0.1:9000}"
PRIMARY_BUCKET="${PRIMARY_BUCKET:-nc-primary}"
EXT_BUCKET="${EXT_BUCKET:-nc-external}"
EXT_MOUNT="${EXT_MOUNT:-archive}"
OUT="${OUT:-$(pwd)/build/d2}"
UNTIL="${UNTIL:-2031-03-01T00:00:00Z}"

DAV="$NC_URL/remote.php/dav/files/$NC_USER"
NS='xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"'
mkdir -p "$OUT"
EVIDENCE="$OUT/evidence.md"
: > "$EVIDENCE"
pass=0
fail=0

log() { printf '%s\n' "$*" | tee -a "$EVIDENCE"; }
block() { log '```text'; log "$1"; log '```'; }
check() {
	if [ "$2" = "1" ]; then pass=$((pass + 1)); log "PASS: $1"; else fail=$((fail + 1)); log "FAIL: $1"; fi
	log ""
}
occ() { php "$NC_ROOT/occ" "$@"; }
s3() { aws --endpoint-url "$S3_ENDPOINT" s3api "$@" 2>&1; }
dav() {
	local method="$1" path="$2" tmp
	shift 2
	tmp="$(mktemp -p "$OUT")"
	STATUS="$(curl -s -o "$tmp" -w '%{http_code}' -u "$NC_USER:$NC_PASS" -X "$method" "$@" "$DAV/$path")"
	BODY="$(cat "$tmp")"
	rm -f "$tmp"
}
message() { sed -n 's:.*<s\:message>\(.*\)</s\:message>.*:\1:p' <<<"$BODY"; }
upload() { dav PUT "$1" --data-binary "D2 acceptance $1 $(date +%s%N)"; }
fileid() {
	dav PROPFIND "$1" -H 'Depth: 0' --data "<?xml version=\"1.0\"?><d:propfind $NS><d:prop><oc:fileid/></d:prop></d:propfind>"
	sed -n 's:.*<oc\:fileid>\([0-9]*\)</oc\:fileid>.*:\1:p' <<<"$BODY"
}
exists() { dav PROPFIND "$1" -H 'Depth: 0'; [ "$STATUS" = "207" ] && echo 1 || echo 0; }
key_of() { echo "urn:oid:$(fileid "$1")"; }
versions() { s3 list-object-versions --bucket "$1" --prefix "$2" --query '{Versions: Versions[?Key==`'"$2"'`].{Key: Key, VersionId: VersionId, IsLatest: IsLatest}, DeleteMarkers: DeleteMarkers[?Key==`'"$2"'`].{Key: Key, VersionId: VersionId}}' --output json; }
count_versions() { s3 list-object-versions --bucket "$1" --prefix "$2" --output json | python3 -c 'import json,sys
d=json.load(sys.stdin) if sys.stdin.readable() else {}
k=sys.argv[1]
print(sum(1 for e in (d.get("Versions") or [])+(d.get("DeleteMarkers") or []) if e["Key"]==k))' "$2" 2>/dev/null || echo 0; }
lock() { s3 put-object-retention --bucket "$1" --key "$2" --retention "{\"Mode\":\"$3\",\"RetainUntilDate\":\"$UNTIL\"}"; }
hold() { s3 put-object-legal-hold --bucket "$1" --key "$2" --legal-hold Status=ON; }
record_of() { occ archiefmeta:show --json "$NC_USER/files/$1" | python3 -c 'import json,sys; f=json.load(sys.stdin)["fields"].get("identificatie-record-id"); print(f["values"][0] if f else "")'; }
loglines() { grep -h "archiefmeta $1" "$NC_ROOT/data/nextcloud.log" | python3 -c 'import json,sys
for line in sys.stdin:
    try: print(json.loads(line)["message"])
    except Exception: pass' | tail -n "${2:-3}"; }

log "# D2 acceptance run $(date -u +%FT%TZ)"
log "Nextcloud $(occ status --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["versionstring"])'), archiefmeta $(occ app:list --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["enabled"]["archiefmeta"])'), storage_lock_enabled=$(occ config:app:get archiefmeta storage_lock_enabled)"
log ""

log "## Scenario 1: a deletion during a retention period is refused"
log ""

log "### 1a. File on primary object storage, GOVERNANCE retention"
upload locked-governance.txt
KEY="$(key_of locked-governance.txt)"
lock "$PRIMARY_BUCKET" "$KEY" GOVERNANCE >/dev/null
log "Object \`$KEY\` in \`$PRIMARY_BUCKET\` locked GOVERNANCE until $UNTIL. Before:"
block "$(versions "$PRIMARY_BUCKET" "$KEY")"
dav DELETE locked-governance.txt
log "\`DELETE /remote.php/dav/files/$NC_USER/locked-governance.txt\` -> HTTP $STATUS, message: $(message)"
block "$(versions "$PRIMARY_BUCKET" "$KEY")"
check "1a refused with 403 and the date, no delete marker, file still in Nextcloud" "$([ "$STATUS" = 403 ] && grep -q '2031' <<<"$(message)" && [ "$(count_versions "$PRIMARY_BUCKET" "$KEY")" = 1 ] && [ "$(exists locked-governance.txt)" = 1 ] && echo 1)"

log "### 1b. File on primary object storage, legal hold"
upload held.txt
KEY="$(key_of held.txt)"
hold "$PRIMARY_BUCKET" "$KEY" >/dev/null
dav DELETE held.txt
log "\`DELETE held.txt\` -> HTTP $STATUS, message: $(message)"
check "1b refused under legal hold" "$([ "$STATUS" = 403 ] && grep -qi 'legal hold' <<<"$(message)" && [ "$(exists held.txt)" = 1 ] && echo 1)"

log "### 1c. Folder with one locked object among others"
dav MKCOL dossier
upload dossier/open.txt
upload dossier/locked.txt
KEY_OPEN="$(key_of dossier/open.txt)"
KEY="$(key_of dossier/locked.txt)"
lock "$PRIMARY_BUCKET" "$KEY" GOVERNANCE >/dev/null
dav DELETE dossier
log "\`DELETE dossier\` -> HTTP $STATUS, message: $(message)"
block "$(versions "$PRIMARY_BUCKET" "$KEY_OPEN")
$(versions "$PRIMARY_BUCKET" "$KEY")"
check "1c folder refused, nothing in it deleted" "$([ "$STATUS" = 403 ] && [ "$(exists dossier/open.txt)" = 1 ] && [ "$(exists dossier/locked.txt)" = 1 ] && [ "$(count_versions "$PRIMARY_BUCKET" "$KEY_OPEN")" = 1 ] && echo 1)"

log "### 1d. Unlocked file behaves exactly as before"
upload unlocked.txt
dav DELETE unlocked.txt
log "\`DELETE unlocked.txt\` -> HTTP $STATUS"
check "1d unlocked file deleted with 204" "$([ "$STATUS" = 204 ] && [ "$(exists unlocked.txt)" = 0 ] && echo 1)"

log "### 1e. S3 external mount, COMPLIANCE retention: delete and rename"
upload "$EXT_MOUNT/compliance.txt"
lock "$EXT_BUCKET" compliance.txt COMPLIANCE >/dev/null
log "Before:"
block "$(versions "$EXT_BUCKET" compliance.txt)"
dav DELETE "$EXT_MOUNT/compliance.txt"
S_DEL="$STATUS"; M_DEL="$(message)"
log "\`DELETE $EXT_MOUNT/compliance.txt\` -> HTTP $S_DEL, message: $M_DEL"
dav MOVE "$EXT_MOUNT/compliance.txt" -H "Destination: $DAV/$EXT_MOUNT/renamed.txt"
S_MOVE="$STATUS"
log "\`MOVE $EXT_MOUNT/compliance.txt -> renamed.txt\` -> HTTP $S_MOVE, message: $(message)"
block "$(versions "$EXT_BUCKET" compliance.txt)"
check "1e external mount refuses delete and rename, object untouched" "$([ "$S_DEL" = 403 ] && [ "$S_MOVE" = 403 ] && [ "$(count_versions "$EXT_BUCKET" compliance.txt)" = 1 ] && [ "$(exists "$EXT_MOUNT/compliance.txt")" = 1 ] && echo 1)"

log "### Log lines (scenario 1)"
block "$(loglines deletion-refused 8)"

log "## Scenario 2: a deletion after a registered destruction decision is carried out"
log ""

log "### 2a. GOVERNANCE retention, destruction decision carried out"
upload destroy-me.txt
upload destroy-me.txt
KEY="$(key_of destroy-me.txt)"
REC="$(record_of destroy-me.txt)"
lock "$PRIMARY_BUCKET" "$KEY" GOVERNANCE >/dev/null
log "Record \`$REC\`, object \`$KEY\`. Before:"
block "$(versions "$PRIMARY_BUCKET" "$KEY")"
block "$ occ archiefmeta:destruction:register VB-2026-001 --date=2026-12-01 --decided-by='Gemeentesecretaris' $REC
$(occ archiefmeta:destruction:register VB-2026-001 --date=2026-12-01 --decided-by='Gemeentesecretaris' --registered-by=admin "$REC" 2>&1)"
OUT_EXEC="$(occ archiefmeta:destruction:execute VB-2026-001 --user=admin 2>&1)"; RC=$?
block "$ occ archiefmeta:destruction:execute VB-2026-001
$OUT_EXEC
(exit $RC)"
log "After:"
block "$(versions "$PRIMARY_BUCKET" "$KEY")"
check "2a destroyed: every version gone from the bucket, file gone from Nextcloud" "$([ "$RC" = 0 ] && [ "$(count_versions "$PRIMARY_BUCKET" "$KEY")" = 0 ] && [ "$(exists destroy-me.txt)" = 0 ] && echo 1)"

log "### 2b. COMPLIANCE retention: destruction refused"
upload compliance-record.txt
KEY="$(key_of compliance-record.txt)"
REC="$(record_of compliance-record.txt)"
lock "$PRIMARY_BUCKET" "$KEY" COMPLIANCE >/dev/null
occ archiefmeta:destruction:register VB-2026-002 --date=2026-12-02 --decided-by='Gemeentesecretaris' "$REC" >/dev/null 2>&1
OUT_EXEC="$(occ archiefmeta:destruction:execute VB-2026-002 --user=admin 2>&1)"; RC=$?
block "$ occ archiefmeta:destruction:execute VB-2026-002
$OUT_EXEC
(exit $RC)"
block "$(versions "$PRIMARY_BUCKET" "$KEY")"
check "2b refused with the retain-until date, object and file kept" "$([ "$RC" != 0 ] && grep -q 'COMPLIANCE mode until 2031' <<<"$OUT_EXEC" && [ "$(count_versions "$PRIMARY_BUCKET" "$KEY")" = 1 ] && [ "$(exists compliance-record.txt)" = 1 ] && echo 1)"

log "### 2c. Legal hold: destruction refused"
upload held-record.txt
KEY="$(key_of held-record.txt)"
REC="$(record_of held-record.txt)"
hold "$PRIMARY_BUCKET" "$KEY" >/dev/null
occ archiefmeta:destruction:register VB-2026-003 --date=2026-12-03 --decided-by='Gemeentesecretaris' "$REC" >/dev/null 2>&1
OUT_EXEC="$(occ archiefmeta:destruction:execute VB-2026-003 --user=admin 2>&1)"; RC=$?
block "$ occ archiefmeta:destruction:execute VB-2026-003
$OUT_EXEC
(exit $RC)"
check "2c refused under legal hold, file kept" "$([ "$RC" != 0 ] && grep -q 'legal hold' <<<"$OUT_EXEC" && [ "$(exists held-record.txt)" = 1 ] && echo 1)"

log "### Registered decisions (read-only listing)"
block "$(occ archiefmeta:destruction:list)"

log "### Log lines (scenario 2)"
block "$(loglines destruction 8)"

log "## Result: $pass passed, $fail failed"
[ "$fail" = 0 ]
