#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Conduction B.V.
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Live proof for the two upstream fixes in tests/Upstream/patches, run once on a stock and once on a
# patched Nextcloud ($VARIANT). Set up by .github/workflows/upstream-fixes.yml:
#   - primary object storage on $PRIMARY_BUCKET (Object Lock) with files_versions_s3 and admin_audit,
#   - an S3 external mount /refusing on a bucket whose account may not delete keys under refused/,
#   - an S3 external mount /plain on a bucket without any deny (the control).
# Cases:
#   1. folder delete refused by the storage (scenario G)          stock 204 / patched refusal
#   2. control: the same folder delete without the deny            204 on both
#   3. delete of a locked version (GOVERNANCE default retention)    stock 500 / patched 403 + reason
#      and of a version under legal hold                            patched 403 + legal hold message
#   4. control: delete of an unlocked version                      204 on both, audit event
# With TRASHBIN=on (files_trashbin enabled, the default in real installations) only the folder cases run,
# as 1t and 2t: a delete on the mount then becomes a move into the trash on primary storage.
#   1t. case 1 with the trash bin on                               stock 204 / patched refusal, nothing left in the trash
#   2t. control: case 2 with the trash bin on                      204, objects gone, the folder in the trash
# Writes evidence to $OUT/evidence.md. Exits non-zero when a check for this variant fails.
set -uo pipefail

NC_URL="${NC_URL:-http://127.0.0.1:8080}"
NC_ROOT="${NC_ROOT:?set NC_ROOT}"
NC_USER="${NC_USER:-admin}"
NC_PASS="${NC_PASS:?set NC_PASS}"
VARIANT="${VARIANT:?set VARIANT to stock or patched}"
S3_ENDPOINT="${S3_ENDPOINT:-http://127.0.0.1:9000}"
PRIMARY_BUCKET="${PRIMARY_BUCKET:-nc-primary}"
DENY_BUCKET="${DENY_BUCKET:-nc-deny}"
PLAIN_BUCKET="${PLAIN_BUCKET:-nc-plain}"
OUT="${OUT:-$(pwd)/build/upstream}"
TRASHBIN="${TRASHBIN:-off}"

DAV="$NC_URL/remote.php/dav"
NS='xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"'
DB="$NC_ROOT/data/owncloud.db"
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
# dav METHOD URL-PATH-UNDER-/remote.php/dav [curl args]: sets STATUS and BODY
dav() {
	local method="$1" path="$2" tmp
	shift 2
	tmp="$(mktemp -p "$OUT")"
	STATUS="$(curl -s -o "$tmp" -w '%{http_code}' -u "$NC_USER:$NC_PASS" -X "$method" "$@" "$DAV/$path")"
	BODY="$(cat "$tmp")"
	rm -f "$tmp"
}
files() { dav "$1" "files/$NC_USER/$2" "${@:3}"; }
message() { sed -n 's:.*<s\:message>\(.*\)</s\:message>.*:\1:p' <<<"$BODY"; }
upload() { files PUT "$1" --data-binary "upstream fixes $1 $(date +%s%N)"; }
# file ids under a folder, as "path fileid" lines, from WebDAV (Depth 1)
ids() {
	files PROPFIND "$1" -H 'Depth: 1' --data "<?xml version=\"1.0\"?><d:propfind $NS><d:prop><oc:fileid/></d:prop></d:propfind>"
	if [ "$STATUS" != 207 ]; then echo "PROPFIND $1 -> HTTP $STATUS"; return; fi
	python3 -c 'import sys,re
body=sys.stdin.read()
for r in re.findall(r"<d:response>(.*?)</d:response>", body, re.S):
    h=re.search(r"<d:href>(.*?)</d:href>", r).group(1)
    i=re.search(r"<oc:fileid>(\d+)</oc:fileid>", r)
    print(h.split("/files/",1)[1], i.group(1) if i else "-")' <<<"$BODY"
}
fileid() {
	files PROPFIND "$1" -H 'Depth: 0' --data "<?xml version=\"1.0\"?><d:propfind $NS><d:prop><oc:fileid/></d:prop></d:propfind>"
	sed -n 's:.*<oc\:fileid>\([0-9]*\)</oc\:fileid>.*:\1:p' <<<"$BODY"
}
# filecache rows of an external storage path prefix
filecache() {
	php -r '$db = new PDO("sqlite:" . $argv[1]);
$s = $db->prepare("SELECT f.fileid, s.id AS storage, f.path FROM oc_filecache f JOIN oc_storages s ON s.numeric_id = f.storage WHERE s.id LIKE ? AND (f.path = ? OR f.path LIKE ?) ORDER BY f.path");
$s->execute(["amazon::external::%", $argv[2], $argv[2] . "/%"]);
foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) { echo $r["fileid"], " ", $r["path"], "\n"; }' "$DB" "$1"
}
listing() { s3 list-objects-v2 --bucket "$1" --query 'Contents[].Key' --output text | tr '\t' '\n'; }
nclog() { python3 -c 'import json,sys
pat=sys.argv[1]
for line in open(sys.argv[2], errors="replace"):
    try: m=json.loads(line).get("message","")
    except Exception: continue
    if pat in m: print(m)' "$1" "${2:-$NC_ROOT/data/nextcloud.log}" 2>/dev/null; }
# The trash as WebDAV lists it (Depth 1): one "name fileid" line per trashed item
trash_items() {
	dav PROPFIND "trashbin/$NC_USER/trash" -H 'Depth: 1' --data "<?xml version=\"1.0\"?><d:propfind $NS><d:prop><oc:fileid/></d:prop></d:propfind>"
	if [ "$STATUS" != 207 ]; then echo "PROPFIND trashbin -> HTTP $STATUS"; return; fi
	python3 -c 'import sys,re,urllib.parse
body=sys.stdin.read()
for r in re.findall(r"<d:response>(.*?)</d:response>", body, re.S):
    h=urllib.parse.unquote(re.search(r"<d:href>(.*?)</d:href>", r).group(1))
    rest=h.split("/trash/",1)[1] if "/trash/" in h else ""
    if not rest.strip("/"): continue
    i=re.search(r"<oc:fileid>(\d+)</oc:fileid>", r)
    print(rest.strip("/"), i.group(1) if i else "-")' <<<"$BODY"
}
# filecache rows of the trash on primary storage (files_trashbin/files/...) whose name starts with $1
trash_filecache() {
	php -r '$db = new PDO("sqlite:" . $argv[1]);
$s = $db->prepare("SELECT f.fileid, s.id AS storage, f.path FROM oc_filecache f JOIN oc_storages s ON s.numeric_id = f.storage WHERE s.id NOT LIKE ? AND f.path LIKE ? ORDER BY f.path");
$s->execute(["amazon::external::%", "files_trashbin/files/" . $argv[2] . "%"]);
foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) { echo $r["fileid"], " ", $r["storage"], " ", $r["path"], "\n"; }' "$DB" "$1"
}
# Version ids Nextcloud lists for a file (oldest last), from the versions endpoint
nc_versions() {
	dav PROPFIND "versions/$NC_USER/versions/$1" -H 'Depth: 1'
	grep -o "<d:href>[^<]*</d:href>" <<<"$BODY" | sed 's:<d\:href>::; s:</d\:href>::' | sed -n "s:^/remote.php/dav/versions/$NC_USER/versions/$1/\(.\+\)$:\1:p"
}
s3_versions() { s3 list-object-versions --bucket "$PRIMARY_BUCKET" --prefix "$1" --query "Versions[?Key=='$1'].[VersionId,IsLatest]" --output text; }
has_version() { s3_versions "$1" | grep -q "^$2"; }
audit_deleted() { local n; n="$(grep -c "Version $1 of file" "$NC_ROOT/data/audit.log" 2>/dev/null)"; echo "${n:-0}"; }
# The older (non-current) S3 version of an object: the one Nextcloud lists as a restorable version
old_version() { s3_versions "$1" | awk '$2 != "True" {print $1; exit}'; }

log "# Upstream fixes, $VARIANT, $(date -u +%FT%TZ)"
log "Nextcloud $(occ status --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["versionstring"])'), files_versions_s3 $(occ app:list --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)["enabled"].get("files_versions_s3"))'), trash bin $TRASHBIN, admin_audit on."
log ""

# ---------------------------------------------------------------------------------------------
folder_case() {
	local mount="$1" folder="$2" bucket="$3" label="$4"
	files MKCOL "$mount/$folder"
	for f in a b c; do upload "$mount/$folder/$f.txt"; done
	local before after
	before="$(ids "$mount/$folder")"
	log "Before, file ids (WebDAV):"
	block "$before"
	log "Bucket \`$bucket\` before:"
	block "$(listing "$bucket")"
	files DELETE "$mount/$folder"
	DEL_STATUS="$STATUS"
	DEL_MESSAGE="$(message)"
	log "\`DELETE /remote.php/dav/files/$NC_USER/$mount/$folder\` -> HTTP $DEL_STATUS${DEL_MESSAGE:+, message: $DEL_MESSAGE}"
	log ""
	log "filecache right after the DELETE:"
	block "$(filecache "$folder")"
	after="$(ids "$mount/$folder")"
	log "File ids after (WebDAV PROPFIND):"
	block "$after"
	log "Bucket \`$bucket\` after:"
	block "$(listing "$bucket")"
	BEFORE_IDS="$(awk '{print $2}' <<<"$before" | sort | tr '\n' ' ')"
	AFTER_IDS="$(awk '{print $2}' <<<"$after" | sort | tr '\n' ' ')"
	OBJECTS_LEFT="$(listing "$bucket" | grep -c "^$folder/" || true)"
	log "$label: ids before [$BEFORE_IDS], after [$AFTER_IDS], objects left under $folder/: $OBJECTS_LEFT"
	log ""
}

if [ "$TRASHBIN" = on ]; then
	trash_case() {
		local folder="$1"
		TRASH_LIST="$(trash_items)"
		TRASH_ROWS="$(trash_filecache "$folder")"
		log "Trash after the DELETE (WebDAV \`trashbin/$NC_USER/trash\`, name and file id):"
		block "${TRASH_LIST:-(empty)}"
		log "Trash rows on primary storage (filecache \`files_trashbin/files/$folder*\`):"
		block "${TRASH_ROWS:-(none)}"
		TRASHED="$(grep -c "^$folder\\.d[0-9]* " <<<"$TRASH_LIST" || true)"
		TRASH_FILES="$(grep -c '\.txt$' <<<"$TRASH_ROWS" || true)"
	}
	log "## Case 1t: folder delete refused by the storage, trash bin on"
	log "Mount \`/refusing\` on \`$DENY_BUCKET\`; its account may not \`s3:DeleteObject\` under \`refused/*\`. With files_trashbin on, the delete is a move into the trash on primary storage: copy, then delete on the mount."
	log ""
	folder_case refusing refused "$DENY_BUCKET" "case 1t"
	trash_case refused
	REFUSED_LOG="$(nclog 'Failed to delete refused/')"
	TRASH_LOG="$(nclog 'trash')"
	log "Log lines naming a refused key:"
	block "${REFUSED_LOG:-(none)}"
	log "Log lines about the trash move:"
	block "${TRASH_LOG:-(none)}"
	log "case 1t: in the trash: $TRASHED folder entr(y/ies), $TRASH_FILES file row(s) on primary storage"
	log ""
	if [ "$VARIANT" = stock ]; then
		check "1t stock: 204 while the objects remain on the mount (the refusal is reported as success)" "$([ "$DEL_STATUS" = 204 ] && [ "$OBJECTS_LEFT" -ge 3 ] && echo 1)"
	else
		check "1t patched: refused (not 204), objects remain, original ids, nothing of the folder left in the trash" "$([ "$DEL_STATUS" != 204 ] && [ "$DEL_STATUS" -ge 400 ] && [ "$OBJECTS_LEFT" -ge 3 ] && [ "$BEFORE_IDS" = "$AFTER_IDS" ] && [ "$TRASHED" = 0 ] && [ "$TRASH_FILES" = 0 ] && echo 1)"
	fi

	log "## Case 2t: control, the same folder delete on a bucket without a deny, trash bin on"
	log ""
	folder_case plain normal "$PLAIN_BUCKET" "case 2t"
	trash_case normal
	check "2t $VARIANT: 204, the objects are gone from the mount, the folder is in the trash" "$([ "$DEL_STATUS" = 204 ] && [ "$OBJECTS_LEFT" = 0 ] && [ "$TRASHED" = 1 ] && echo 1)"

	log "Result ($VARIANT, trash bin on): $pass passed, $fail failed"
	[ "$fail" = 0 ]
	exit
fi

log "## Case 1: folder delete refused by the storage (scenario G)"
log "Mount \`/refusing\` on \`$DENY_BUCKET\`; its account may not \`s3:DeleteObject\` under \`refused/*\`."
log ""
folder_case refusing refused "$DENY_BUCKET" "case 1"
REFUSED_LOG="$(nclog 'Failed to delete refused/')"
log "Log lines naming a refused key:"
block "${REFUSED_LOG:-(none)}"
if [ "$VARIANT" = stock ]; then
	check "1 stock: 204, objects remain, the files got new ids" "$([ "$DEL_STATUS" = 204 ] && [ "$OBJECTS_LEFT" -ge 3 ] && [ -n "$AFTER_IDS" ] && [ "$BEFORE_IDS" != "$AFTER_IDS" ] && echo 1)"
else
	check "1 patched: refused (not 204), objects remain, original ids, one log line per refused key" "$([ "$DEL_STATUS" != 204 ] && [ "$DEL_STATUS" -ge 400 ] && [ "$OBJECTS_LEFT" -ge 3 ] && [ "$BEFORE_IDS" = "$AFTER_IDS" ] && [ "$(grep -c . <<<"$REFUSED_LOG")" -ge 3 ] && echo 1)"
fi

log "## Case 2: control, the same folder delete on a bucket without a deny"
log ""
folder_case plain normal "$PLAIN_BUCKET" "case 2"
check "2 $VARIANT: 204 and the objects are gone" "$([ "$DEL_STATUS" = 204 ] && [ "$OBJECTS_LEFT" = 0 ] && echo 1)"

# ---------------------------------------------------------------------------------------------
log "## Case 3: delete of a locked version (primary storage, files_versions_s3)"
s3 put-object-lock-configuration --bucket "$PRIMARY_BUCKET" --object-lock-configuration '{"ObjectLockEnabled":"Enabled","Rule":{"DefaultRetention":{"Mode":"GOVERNANCE","Days":1}}}' >/dev/null
log "Bucket default retention: GOVERNANCE 1 day."
block "$(s3 get-object-lock-configuration --bucket "$PRIMARY_BUCKET")"
upload locked.txt
sleep 1
upload locked.txt
ID="$(fileid locked.txt)"
KEY="urn:oid:$ID"
s3 put-object-lock-configuration --bucket "$PRIMARY_BUCKET" --object-lock-configuration '{"ObjectLockEnabled":"Enabled"}' >/dev/null
VERSIONS="$(nc_versions "$ID")"
OLD="$(old_version "$KEY")"
log "\`locked.txt\` file id $ID, object \`$KEY\`. S3 versions (id, latest):"
block "$(s3_versions "$KEY")"
log "Versions Nextcloud lists: $(tr '\n' ' ' <<<"$VERSIONS")"
block "$(s3 get-object-retention --bucket "$PRIMARY_BUCKET" --key "$KEY" --version-id "$OLD")"
dav DELETE "versions/$NC_USER/versions/$ID/$OLD"
LOCK_STATUS="$STATUS"
LOCK_MESSAGE="$(message)"
log "\`DELETE /remote.php/dav/versions/$NC_USER/versions/$ID/$OLD\` -> HTTP $LOCK_STATUS"
block "$BODY"
LEAK="$(grep -c -e '127.0.0.1:9000' -e "$S3_ENDPOINT" <<<"$BODY" || true)"
log "Version still in the bucket afterwards:"
block "$(s3_versions "$KEY")"
log "Audit lines for this version: $(audit_deleted "$OLD")"
log ""
if [ "$VARIANT" = stock ]; then
	check "3 stock: 500" "$([ "$LOCK_STATUS" = 500 ] && has_version "$KEY" "$OLD" && echo 1)"
else
	check "3 patched: 403 with the retention date, version kept, no audit event, no endpoint in the body" "$([ "$LOCK_STATUS" = 403 ] && grep -q 'protected by the storage until' <<<"$LOCK_MESSAGE" && has_version "$KEY" "$OLD" && [ "$(audit_deleted "$OLD")" = 0 ] && [ "$LEAK" = 0 ] && echo 1)"
fi

log "### Case 3b: version under legal hold"
upload held.txt
sleep 1
upload held.txt
ID="$(fileid held.txt)"
KEY="urn:oid:$ID"
OLD="$(old_version "$KEY")"
log "Versions Nextcloud lists: $(nc_versions "$ID" | tr '\n' ' ')"
s3 put-object-legal-hold --bucket "$PRIMARY_BUCKET" --key "$KEY" --version-id "$OLD" --legal-hold Status=ON >/dev/null
block "$(s3 get-object-legal-hold --bucket "$PRIMARY_BUCKET" --key "$KEY" --version-id "$OLD")"
dav DELETE "versions/$NC_USER/versions/$ID/$OLD"
HOLD_STATUS="$STATUS"
HOLD_MESSAGE="$(message)"
log "\`DELETE /remote.php/dav/versions/$NC_USER/versions/$ID/$OLD\` -> HTTP $HOLD_STATUS"
block "$BODY"
LEAK="$(grep -c -e '127.0.0.1:9000' -e "$S3_ENDPOINT" <<<"$BODY" || true)"
log "Version still in the bucket afterwards:"
block "$(s3_versions "$KEY")"
if [ "$VARIANT" = stock ]; then
	check "3b stock: refused with a server error, version kept" "$([ "$HOLD_STATUS" -ge 500 ] && has_version "$KEY" "$OLD" && echo 1)"
else
	check "3b patched: 403 with the legal hold message, version kept, no endpoint in the body" "$([ "$HOLD_STATUS" = 403 ] && grep -qi 'legal hold' <<<"$HOLD_MESSAGE" && has_version "$KEY" "$OLD" && [ "$(audit_deleted "$OLD")" = 0 ] && [ "$LEAK" = 0 ] && echo 1)"
fi

log "## Case 4: control, delete of an unlocked version"
upload free.txt
sleep 1
upload free.txt
ID="$(fileid free.txt)"
KEY="urn:oid:$ID"
OLD="$(old_version "$KEY")"
log "Versions Nextcloud lists: $(nc_versions "$ID" | tr '\n' ' ')"
log "S3 versions before:"
block "$(s3_versions "$KEY")"
dav DELETE "versions/$NC_USER/versions/$ID/$OLD"
FREE_STATUS="$STATUS"
log "\`DELETE /remote.php/dav/versions/$NC_USER/versions/$ID/$OLD\` -> HTTP $FREE_STATUS"
log "S3 versions after:"
block "$(s3_versions "$KEY")"
log "Audit lines:"
block "$(grep "Version $OLD of file" "$NC_ROOT/data/audit.log" 2>/dev/null | python3 -c 'import json,sys
for l in sys.stdin:
    try: print(json.loads(l)["message"])
    except Exception: print(l.strip())')"
check "4 $VARIANT: 204, version gone, audit event present" "$([ "$FREE_STATUS" = 204 ] && ! has_version "$KEY" "$OLD" && [ "$(audit_deleted "$OLD")" -ge 1 ] && echo 1)"

log "## Warnings and errors logged by files_versions_s3 and files_external"
block "$(python3 -c 'import json,sys
for line in open(sys.argv[1], errors="replace"):
    try: d=json.loads(line)
    except Exception: continue
    if d.get("app") in ("files_versions_s3","files_external") or "refused" in d.get("message",""):
        print(d.get("level"), d.get("app"), d.get("message","")[:300])' "$NC_ROOT/data/nextcloud.log" | tail -20)"

log "Result ($VARIANT): $pass passed, $fail failed"
[ "$fail" = 0 ]
