#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Conduction B.V.
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Live proof of the durable record ID against Nextcloud with S3 external mounts. It shows that:
#   a. a file gets a record ID on upload, and the S3 object carries it as a tag;
#   b. the ID stays the same after rename, move and a new upload, and the new S3 version carries the tag;
#   c. a copy gets a different ID, and its copied tag is overwritten;
#   d. on a bucket whose policy denies deletes inside folderG/ (scenario G), a folder delete gives the
#      files new file IDs, and occ archiefmeta:resolve still finds each record under its new file ID;
#   e. the OCS resolve endpoint answers for the owner and not for another user.
#
# Evidence (commands and real outputs) is written to $OUT/evidence.md.
# Defaults match the vng-ol test environment. The MinIO client runs inside the MinIO container.
# Passwords for the two test users have no default: set TEST_PASS and OTHER_PASS.
set -uo pipefail

NC_URL="${NC_URL:-http://127.0.0.1:8310}"
NC_CONTAINER="${NC_CONTAINER:-vng-ol-nextcloud}"
TEST_USER="${TEST_USER:-recordtest}"
TEST_PASS="${TEST_PASS:?set TEST_PASS}"
OTHER_USER="${OTHER_USER:-recordother}"
OTHER_PASS="${OTHER_PASS:?set OTHER_PASS}"
MINIO_CONTAINER="${MINIO_CONTAINER:-vng-ol-minio}"
EXTERNAL_BUCKET="${EXTERNAL_BUCKET:-vng-ol-external}"
EXTERNAL_MOUNT="${EXTERNAL_MOUNT:-ext-external}"
PARTIAL_BUCKET="${PARTIAL_BUCKET:-vng-ol-partial}"
PARTIAL_MOUNT="${PARTIAL_MOUNT:-ext-partial}"
OUT="${OUT:-$(cd "$(dirname "$0")/../.." && pwd)/build/record-id}"

RUN_ID="$(date +%s)"
DIR="d5-$RUN_ID"
DAV="$NC_URL/remote.php/dav/files/$TEST_USER"
NS='xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns"'

mkdir -p "$OUT"
EVIDENCE="$OUT/evidence.md"
: > "$EVIDENCE"
pass=0
fail=0

log() { printf '%s\n' "$*" | tee -a "$EVIDENCE"; }
block() { log '```text'; log "$1"; log '```'; }
check() {
	if [ "$2" = "1" ]; then pass=$((pass + 1)); log "PASS: $1"; else fail=$((fail + 1)); log "FAIL: $1"; fi
}
occ() { docker exec -u www-data "$NC_CONTAINER" php occ "$@"; }
# The MinIO client inside the MinIO container, with the server's root credentials from its environment.
mc() { docker exec -e MC_CONFIG_DIR=/tmp/.mc-record-id "$MINIO_CONTAINER" sh -c 'mc alias set s3 http://127.0.0.1:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null && '"$1" 2>&1; }
# dav <method> <path> [extra curl args...] -> sets STATUS and BODY
dav() {
	local method="$1" path="$2" tmp
	shift 2
	tmp="$(mktemp -p "$OUT")"
	STATUS="$(curl -s -o "$tmp" -w '%{http_code}' -u "$TEST_USER:$TEST_PASS" -X "$method" "$@" "$DAV/$path")"
	BODY="$(cat "$tmp")"
	rm -f "$tmp"
}
fileid() {
	dav PROPFIND "$1" -H 'Depth: 0' --data "<?xml version=\"1.0\"?><d:propfind $NS><d:prop><oc:fileid/></d:prop></d:propfind>"
	sed -n 's:.*<oc\:fileid>\([0-9]*\)</oc\:fileid>.*:\1:p' <<<"$BODY"
}
record_of() { occ archiefmeta:show --json "$1" | python3 -c 'import json,sys; f=json.load(sys.stdin)["fields"].get("identificatie-record-id"); print(f["values"][0] if f else "")'; }
tag_of() { mc "mc tag list --json ${2:+--version-id '$2'} '$1'" | python3 -c 'import json,sys
for line in sys.stdin:
    try: d=json.loads(line)
    except ValueError: continue
    print((d.get("tagset") or {}).get("archiefmeta-record-id",""))'; }

log "# archiefmeta record ID live run $RUN_ID"
log "Nextcloud: $NC_URL ($(occ status --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["versionstring"])')), archiefmeta $(occ app:list --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["enabled"]["archiefmeta"])')"
log ""

for pair in "$TEST_USER:$TEST_PASS" "$OTHER_USER:$OTHER_PASS"; do
	user="${pair%%:*}"
	if ! occ user:info "$user" >/dev/null 2>&1; then
		docker exec -u www-data -e OC_PASS="${pair#*:}" "$NC_CONTAINER" php occ user:add --password-from-env "$user" >/dev/null
	fi
done

log "## a. Record ID on upload, carried as an S3 tag"
dav MKCOL "$EXTERNAL_MOUNT/$DIR"
dav PUT "$EXTERNAL_MOUNT/$DIR/besluit.txt" --data-binary "Besluit versie 1 ($RUN_ID)"
check "upload to $EXTERNAL_MOUNT (HTTP $STATUS)" "$([ "$STATUS" = 201 ] && echo 1)"
A_ID="$(fileid "$EXTERNAL_MOUNT/$DIR/besluit.txt")"
RECORD="$(record_of "$A_ID")"
log "fileid $A_ID, record ID $RECORD"
block "$ occ archiefmeta:show $A_ID
$(occ archiefmeta:show "$A_ID")"
block "$ mc tag list s3/$EXTERNAL_BUCKET/$DIR/besluit.txt
$(mc "mc tag list 's3/$EXTERNAL_BUCKET/$DIR/besluit.txt'")"
check "record ID assigned on upload" "$([ -n "$RECORD" ] && echo 1)"
check "S3 tag carries the record ID" "$([ "$(tag_of "s3/$EXTERNAL_BUCKET/$DIR/besluit.txt")" = "$RECORD" ] && echo 1)"
log ""

log "## b. Same ID after rename, move and a new upload"
dav MOVE "$EXTERNAL_MOUNT/$DIR/besluit.txt" -H "Destination: $DAV/$EXTERNAL_MOUNT/$DIR/besluit-hernoemd.txt"
log "rename -> HTTP $STATUS"
B_RENAME_ID="$(fileid "$EXTERNAL_MOUNT/$DIR/besluit-hernoemd.txt")"
check "rename keeps the record ID (fileid $B_RENAME_ID)" "$([ "$(record_of "$B_RENAME_ID")" = "$RECORD" ] && echo 1)"
check "renamed object carries the tag" "$([ "$(tag_of "s3/$EXTERNAL_BUCKET/$DIR/besluit-hernoemd.txt")" = "$RECORD" ] && echo 1)"

dav MKCOL "$EXTERNAL_MOUNT/$DIR/archief"
dav MOVE "$EXTERNAL_MOUNT/$DIR/besluit-hernoemd.txt" -H "Destination: $DAV/$EXTERNAL_MOUNT/$DIR/archief/besluit-hernoemd.txt"
log "move -> HTTP $STATUS"
MOVED="$EXTERNAL_MOUNT/$DIR/archief/besluit-hernoemd.txt"
B_MOVE_ID="$(fileid "$MOVED")"
check "move keeps the record ID (fileid $B_MOVE_ID)" "$([ "$(record_of "$B_MOVE_ID")" = "$RECORD" ] && echo 1)"

dav PUT "$MOVED" --data-binary "Besluit versie 2 ($RUN_ID)"
log "new upload -> HTTP $STATUS"
B_WRITE_ID="$(fileid "$MOVED")"
check "new upload keeps the record ID (fileid $B_WRITE_ID)" "$([ "$(record_of "$B_WRITE_ID")" = "$RECORD" ] && echo 1)"
VERSIONS="$(mc "mc ls --versions 's3/$EXTERNAL_BUCKET/$DIR/archief/besluit-hernoemd.txt'")"
block "$ mc ls --versions s3/$EXTERNAL_BUCKET/$DIR/archief/besluit-hernoemd.txt
$VERSIONS"
LATEST_VERSION="$(mc "mc stat --json 's3/$EXTERNAL_BUCKET/$DIR/archief/besluit-hernoemd.txt'" | python3 -c 'import json,sys; print(json.load(sys.stdin).get("versionID",""))')"
block "$ mc tag list --version-id $LATEST_VERSION s3/$EXTERNAL_BUCKET/$DIR/archief/besluit-hernoemd.txt
$(mc "mc tag list --version-id '$LATEST_VERSION' 's3/$EXTERNAL_BUCKET/$DIR/archief/besluit-hernoemd.txt'")"
check "the new S3 version ($LATEST_VERSION) carries the tag" "$([ -n "$LATEST_VERSION" ] && [ "$(tag_of "s3/$EXTERNAL_BUCKET/$DIR/archief/besluit-hernoemd.txt" "$LATEST_VERSION")" = "$RECORD" ] && echo 1)"
log ""

log "## c. A copy gets a different ID"
dav COPY "$MOVED" -H "Destination: $DAV/$EXTERNAL_MOUNT/$DIR/kopie.txt"
log "copy -> HTTP $STATUS"
C_ID="$(fileid "$EXTERNAL_MOUNT/$DIR/kopie.txt")"
COPY_RECORD="$(record_of "$C_ID")"
block "$ occ archiefmeta:show $C_ID
$(occ archiefmeta:show "$C_ID")"
check "copy (fileid $C_ID) has its own record ID $COPY_RECORD" "$([ -n "$COPY_RECORD" ] && [ "$COPY_RECORD" != "$RECORD" ] && echo 1)"
check "copy's S3 tag is overwritten with its own ID" "$([ "$(tag_of "s3/$EXTERNAL_BUCKET/$DIR/kopie.txt")" = "$COPY_RECORD" ] && echo 1)"
check "original keeps its ID" "$([ "$(record_of "$B_WRITE_ID")" = "$RECORD" ] && echo 1)"
log ""

log "## d. Scenario G: refused folder delete gives new file IDs, the records follow"
G="$PARTIAL_MOUNT/folderG/$DIR"
dav MKCOL "$PARTIAL_MOUNT/folderG"
dav MKCOL "$G"
declare -A G_BEFORE G_RECORD
for f in g1 g2 g3; do
	dav PUT "$G/$f.txt" --data-binary "$f ($RUN_ID)"
	G_BEFORE[$f]="$(fileid "$G/$f.txt")"
	G_RECORD[$f]="$(record_of "${G_BEFORE[$f]}")"
	log "$f.txt: fileid ${G_BEFORE[$f]}, record ${G_RECORD[$f]}, S3 tag $(tag_of "s3/$PARTIAL_BUCKET/folderG/$DIR/$f.txt")"
done
# As in Setup G, the folder deleted is folderG itself: the policy lets S3 delete its marker but
# refuses every key under folderG/. Deleting a subfolder is refused as a whole (scenario F).
dav DELETE "$PARTIAL_MOUNT/folderG"
log "DELETE $PARTIAL_MOUNT/folderG -> HTTP $STATUS"
block "$ mc ls --recursive s3/$PARTIAL_BUCKET/folderG/$DIR/
$(mc "mc ls --recursive 's3/$PARTIAL_BUCKET/folderG/$DIR/'")"
for f in g1 g2 g3; do
	after="$(fileid "$G/$f.txt")"
	check "$f.txt: the new file ID $after already carries the record, before any resolve" "$([ "$(record_of "$after")" = "${G_RECORD[$f]}" ] && echo 1)"
	resolved="$(occ archiefmeta:resolve "${G_RECORD[$f]}")"
	block "$ occ archiefmeta:resolve ${G_RECORD[$f]}
$resolved"
	check "$f.txt: file ID changed (${G_BEFORE[$f]} -> $after)" "$([ -n "$after" ] && [ "$after" != "${G_BEFORE[$f]}" ] && echo 1)"
	check "$f.txt: resolve finds the record under the new file ID $after" "$(grep -q "^fileId: *$after\$" <<<"$resolved" && echo 1)"
done
log ""

log "## e. OCS resolve respects access"
dav PUT "$DIR-eigen.txt" --data-binary "Alleen voor $TEST_USER ($RUN_ID)"
E_ID="$(fileid "$DIR-eigen.txt")"
E_RECORD="$(record_of "$E_ID")"
ocs() { curl -s -w ' HTTP %{http_code}' -u "$1" -H 'OCS-APIRequest: true' "$NC_URL/ocs/v2.php/apps/archiefmeta/api/v1/records/$2?format=json"; }
owner="$(ocs "$TEST_USER:$TEST_PASS" "$E_RECORD")"
other="$(ocs "$OTHER_USER:$OTHER_PASS" "$E_RECORD")"
moved="$(ocs "$TEST_USER:$TEST_PASS" "$RECORD")"
block "$ GET records/$E_RECORD as $TEST_USER
$owner
$ GET records/$E_RECORD as $OTHER_USER
$other
$ GET records/$RECORD as $TEST_USER
$moved"
check "owner resolves a private file (fileid $E_ID)" "$(grep -q "\"fileId\":$E_ID" <<<"$owner" && echo 1)"
check "another user gets 404 for the same record" "$(grep -q 'HTTP 404$' <<<"$other" && echo 1)"
check "owner resolves the renamed, moved and rewritten file to fileid $B_WRITE_ID" "$(grep -q "\"fileId\":$B_WRITE_ID" <<<"$moved" && echo 1)"
log ""

log "Result: $pass passed, $fail failed"
echo "RECORD_FILE_ID=$B_WRITE_ID" > "$OUT/ids.env"
echo "COPY_FILE_ID=$C_ID" >> "$OUT/ids.env"
echo "DIR=$DIR" >> "$OUT/ids.env"
echo "PRIVATE_FILE_ID=$E_ID" >> "$OUT/ids.env"
[ "$fail" = 0 ]
