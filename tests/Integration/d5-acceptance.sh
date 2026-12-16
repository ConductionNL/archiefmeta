#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Conduction B.V.
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# D5 acceptance: the durable record ID.
#   2. The resolver (resolver/) redirects /r/<record-id> to the Nextcloud that holds the record, which
#      redirects to the current file; it can be rebuilt from the record ID tags in the bucket alone.
#   3. The record ID stays the same after rename, move and moves across storages: primary S3, an S3
#      external mount and a local external mount, in every direction, for a file and for a folder.
#
# Runs against a Nextcloud whose primary storage is $PRIMARY_BUCKET, with an S3 mount $EXT_MOUNT on
# $EXT_BUCKET and a local mount $LOCAL_MOUNT, and a resolver on $RESOLVER_URL. Needs the aws CLI.
# Writes evidence to $OUT/evidence.md.
set -uo pipefail

NC_URL="${NC_URL:-http://127.0.0.1:8080}"
NC_ROOT="${NC_ROOT:?set NC_ROOT}"
NC_USER="${NC_USER:-admin}"
NC_PASS="${NC_PASS:?set NC_PASS}"
S3_ENDPOINT="${S3_ENDPOINT:-http://127.0.0.1:9000}"
PRIMARY_BUCKET="${PRIMARY_BUCKET:-nc-primary}"
EXT_BUCKET="${EXT_BUCKET:-nc-external}"
EXT_MOUNT="${EXT_MOUNT:-archive}"
LOCAL_MOUNT="${LOCAL_MOUNT:-local}"
RESOLVER_URL="${RESOLVER_URL:-http://127.0.0.1:8090}"
RESOLVER_ROOT="${RESOLVER_ROOT:?set RESOLVER_ROOT}"
RESOLVER_DB="${RESOLVER_DB:?set RESOLVER_DB}"
OUT="${OUT:-$(pwd)/build/d5}"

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
fileid() {
	dav PROPFIND "$1" -H 'Depth: 0' --data "<?xml version=\"1.0\"?><d:propfind $NS><d:prop><oc:fileid/></d:prop></d:propfind>"
	sed -n 's:.*<oc\:fileid>\([0-9]*\)</oc\:fileid>.*:\1:p' <<<"$BODY"
}
record_of() { occ archiefmeta:show --json "$NC_USER/files/$1" | python3 -c 'import json,sys; f=json.load(sys.stdin)["fields"].get("identificatie-record-id"); print(f["values"][0] if f else "")'; }
carrier_of() { occ archiefmeta:show --json "$NC_USER/files/$1" | python3 -c 'import json,sys; f=json.load(sys.stdin)["fields"].get("identificatie-record-id"); print((f or {}).get("details",{}).get("carrier",""))'; }
tag_of() { s3 get-object-tagging --bucket "$1" --key "$2" --output json | python3 -c 'import json,sys
try: d=json.load(sys.stdin)
except ValueError: d={}
print(next((t["Value"] for t in d.get("TagSet",[]) if t["Key"]=="archiefmeta-record-id"), ""))'; }
move() { dav MOVE "$1" -H "Destination: $DAV/$2"; }
# location <url> [curl args...] -> STATUS and LOCATION of the first answer, without following it
location() {
	local url="$1"
	shift
	if [ -z "$url" ]; then STATUS=""; LOCATION=""; return; fi
	read -r STATUS LOCATION < <(curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' "$@" "$url")
}

# step <label> <path now> <storage kind> -> one table row; checks the record ID is still $RID
ROWS=""
ok_all=1
step() {
	local label="$1" path="$2" kind="$3" id rid tag=""
	id="$(fileid "$path")"
	rid="$(record_of "$path")"
	case "$kind" in
		primary) tag="$(tag_of "$PRIMARY_BUCKET" "urn:oid:$id")" ;;
		s3) tag="$(tag_of "$EXT_BUCKET" "${path#"$EXT_MOUNT"/}")" ;;
		local) tag="(none: not S3)" ;;
	esac
	ROWS+="| $label | \`$path\` | $kind | $id | \`$rid\` | ${tag:+\`$tag\`} | $(carrier_of "$path") |"$'\n'
	[ "$rid" = "$RID" ] || ok_all=0
	{ [ "$kind" = local ] || [ "$tag" = "$RID" ]; } || ok_all=0
}

log "# D5 acceptance run $(date -u +%FT%TZ)"
log "Nextcloud $(occ status --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["versionstring"])'), archiefmeta $(occ app:list --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["enabled"]["archiefmeta"])')"
log ""
block "$(occ files_external:list --output=plain 2>&1 | sed -E 's/(key|secret): [^,]*/\1: <redacted>/g')"

log "## Criterion 3: the record ID survives rename, move and storage changes"
log ""
dav PUT journey.txt --data-binary "D5 journey $(date +%s%N)"
RID="$(record_of journey.txt)"
log "Uploaded \`journey.txt\` to primary storage: record \`$RID\`."
log ""
step "upload" journey.txt primary
move journey.txt journey-renamed.txt; step "rename (MOVE $STATUS)" journey-renamed.txt primary
dav MKCOL trip
move journey-renamed.txt trip/journey.txt; step "move into a folder (MOVE $STATUS)" trip/journey.txt primary
move trip/journey.txt "$EXT_MOUNT/journey.txt"; step "primary S3 to S3 mount (MOVE $STATUS)" "$EXT_MOUNT/journey.txt" s3
move "$EXT_MOUNT/journey.txt" "$LOCAL_MOUNT/journey.txt"; step "S3 mount to local mount (MOVE $STATUS)" "$LOCAL_MOUNT/journey.txt" local
move "$LOCAL_MOUNT/journey.txt" "$EXT_MOUNT/journey.txt"; step "local mount to S3 mount (MOVE $STATUS)" "$EXT_MOUNT/journey.txt" s3
move "$EXT_MOUNT/journey.txt" journey.txt; step "S3 mount to primary S3 (MOVE $STATUS)" journey.txt primary
move journey.txt "$LOCAL_MOUNT/journey.txt"; step "primary S3 to local mount (MOVE $STATUS)" "$LOCAL_MOUNT/journey.txt" local
move "$LOCAL_MOUNT/journey.txt" journey-final.txt; step "local mount to primary S3 (MOVE $STATUS)" journey-final.txt primary
log "| Step | Path | Storage | File ID | Record ID | S3 tag | Carrier |"
log "|---|---|---|---|---|---|---|"
log "${ROWS%$'\n'}"
log ""
check "3a one record ID through rename, move and six storage changes; the S3 tag follows the object" "$ok_all"

log "### Folder moved across storages"
dav MKCOL dossier-d5
dav PUT dossier-d5/one.txt --data-binary "one $(date +%s%N)"
dav PUT dossier-d5/two.txt --data-binary "two $(date +%s%N)"
R1="$(record_of dossier-d5/one.txt)"; R2="$(record_of dossier-d5/two.txt)"
I1="$(fileid dossier-d5/one.txt)"; I2="$(fileid dossier-d5/two.txt)"
move dossier-d5 "$EXT_MOUNT/dossier-d5"
N1="$(record_of "$EXT_MOUNT/dossier-d5/one.txt")"; N2="$(record_of "$EXT_MOUNT/dossier-d5/two.txt")"
J1="$(fileid "$EXT_MOUNT/dossier-d5/one.txt")"; J2="$(fileid "$EXT_MOUNT/dossier-d5/two.txt")"
block "MOVE dossier-d5 -> $EXT_MOUNT/dossier-d5: HTTP $STATUS
one.txt  file $I1 -> $J1  record $R1 -> $N1  tag $(tag_of "$EXT_BUCKET" dossier-d5/one.txt)
two.txt  file $I2 -> $J2  record $R2 -> $N2  tag $(tag_of "$EXT_BUCKET" dossier-d5/two.txt)"
check "3b every file in a folder moved across storages keeps its record ID, and the new objects carry it" "$([ -n "$R1" ] && [ "$R1" = "$N1" ] && [ "$R2" = "$N2" ] && [ "$(tag_of "$EXT_BUCKET" dossier-d5/one.txt)" = "$R1" ] && [ "$(tag_of "$EXT_BUCKET" dossier-d5/two.txt)" = "$R2" ] && echo 1)"

log "### A copy is a new record"
dav COPY journey-final.txt -H "Destination: $DAV/journey-copy.txt"
RC="$(record_of journey-copy.txt)"
log "COPY journey-final.txt -> journey-copy.txt: HTTP $STATUS, record \`$RC\`"
check "3c a real copy gets its own record ID" "$([ -n "$RC" ] && [ "$RC" != "$RID" ] && echo 1)"

log "### Log lines"
block "$(grep -h 'archiefmeta: record' "$NC_ROOT/data/nextcloud.log" | python3 -c 'import json,sys
for line in sys.stdin:
    try: print(json.loads(line)["message"])
    except Exception: pass' | grep "$RID" | tail -n 12)"

log "## Criterion 2: the resolver"
log ""
block "$ occ archiefmeta:resolver:export
$(occ archiefmeta:resolver:export 2>&1)"
NOW_ID="$(fileid journey-final.txt)"
location "$RESOLVER_URL/r/$RID"
R_STATUS="$STATUS"; R_LOC="$LOCATION"
log "\`GET $RESOLVER_URL/r/$RID\` -> HTTP $R_STATUS, Location: $R_LOC"
location "$R_LOC" -u "$NC_USER:$NC_PASS"
N_STATUS="$STATUS"; N_LOC="$LOCATION"
log "\`GET $R_LOC\` (logged in) -> HTTP $N_STATUS, Location: $N_LOC"
location "$R_LOC" -H 'Accept: text/html'
log "\`GET $R_LOC\` (not logged in, as a browser) -> HTTP $STATUS, Location: $LOCATION"
U_STATUS="$STATUS"; U_LOC="$LOCATION"
check "2a resolver -> Nextcloud -> current file (file $NOW_ID); without login Nextcloud asks to log in" "$([ "$R_STATUS" = 302 ] && [ "$R_LOC" = "$NC_URL/index.php/apps/archiefmeta/r/$RID" ] && [ "$N_STATUS" = 303 ] && [[ "$N_LOC" == */index.php/f/$NOW_ID ]] && [[ "$U_STATUS" =~ ^30[23]$ ]] && [[ "$U_LOC" == *login* ]] && echo 1)"

log "### The same reference after the file moved to other storage"
move journey-final.txt "$EXT_MOUNT/journey-final.txt"
NOW_ID="$(fileid "$EXT_MOUNT/journey-final.txt")"
location "$RESOLVER_URL/r/$RID"
location "$LOCATION" -u "$NC_USER:$NC_PASS"
log "After MOVE to \`$EXT_MOUNT/journey-final.txt\` (file $NOW_ID): the same reference ends at HTTP $STATUS, Location: $LOCATION"
check "2b the reference still leads to the file after a storage change" "$([ "$STATUS" = 303 ] && [[ "$LOCATION" == */index.php/f/$NOW_ID ]] && echo 1)"

log "### Rebuilt from the bucket tags alone"
block "$ php resolver/bin/rebuild-from-bucket.php --endpoint=$S3_ENDPOINT --bucket=$EXT_BUCKET --nextcloud=$NC_URL --clear
$(cd "$RESOLVER_ROOT" && AWS_ACCESS_KEY_ID="${SCAN_KEY:-$AWS_ACCESS_KEY_ID}" AWS_SECRET_ACCESS_KEY="${SCAN_SECRET:-$AWS_SECRET_ACCESS_KEY}" php bin/rebuild-from-bucket.php --endpoint="$S3_ENDPOINT" --bucket="$EXT_BUCKET" --nextcloud="$NC_URL" --db="$RESOLVER_DB" --clear 2>&1)"
location "$RESOLVER_URL/r/$RID"
REB_STATUS="$STATUS"
log "\`GET $RESOLVER_URL/r/$RID\` -> HTTP $STATUS, Location: $LOCATION"
location "$RESOLVER_URL/r/00000000-0000-7000-8000-000000000000"
UNK="$STATUS"
log "\`GET $RESOLVER_URL/r/00000000-0000-7000-8000-000000000000\` (unknown) -> HTTP $UNK"
check "2c an index rebuilt from the bucket alone resolves the record; an unknown record is 404" "$([ "$REB_STATUS" = 302 ] && [ "$UNK" = 404 ] && echo 1)"

log "### A record no file holds any more"
dav DELETE "$EXT_MOUNT/journey-final.txt"
DEL="$STATUS"
# The trash bin keeps the file (and its record) until it is emptied; empty it.
occ trashbin:cleanup --all-users >/dev/null 2>&1
occ archiefmeta:resolve "$RID" >/dev/null 2>&1
occ archiefmeta:resolver:export >/dev/null 2>&1
location "$RESOLVER_URL/r/$RID"
log "After DELETE (HTTP $DEL), emptying the trash bin and an export: \`GET $RESOLVER_URL/r/$RID\` -> HTTP $STATUS"
check "2d a record whose file is gone answers 410" "$([ "$STATUS" = 410 ] && echo 1)"
location "$RESOLVER_URL/health"
log "Resolver health: HTTP $STATUS"

echo "folder-move=$J1:/$EXT_MOUNT/dossier-d5" > "$OUT/screenshot-targets"
log "## Result: $pass passed, $fail failed"
[ "$fail" = 0 ]
