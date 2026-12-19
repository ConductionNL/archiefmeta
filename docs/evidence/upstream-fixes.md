---
title: Upstream fixes, live proof
sidebar_position: 7
description: Two Nextcloud delete fixes run stock and patched against Nextcloud 35 on MinIO with Object Lock, before they are submitted upstream.
---

# Upstream fixes, live proof

Two small fixes for Nextcloud, each with unit tests, run here against a real Nextcloud for the first time. Every case ran twice on the same setup: once on stock code and once with the patch applied. The folder cases also ran with the trash bin on (1t, 2t), as in real installations.

| Patch | Repository and base | What it changes |
|---|---|---|
| [`server-batchdelete.patch`](https://github.com/ConductionNL/archiefmeta/blob/development/tests/Upstream/patches/server-batchdelete.patch) | nextcloud/server master `6888a65e5` | `AmazonS3::batchDelete()` (files_external) reads the `Errors` of `DeleteObjects`, logs every refused key and returns false. A folder delete the storage refuses then fails instead of answering 204. Related: nextcloud/server#67573, scenario G of [S3 Object Lock deletes](./s3-object-lock-deletes.md). |
| [`files_versions_s3-refused-delete.patch`](https://github.com/ConductionNL/archiefmeta/blob/development/tests/Upstream/patches/files_versions_s3-refused-delete.patch) | nextcloud/files_versions_s3 master `2e00595` (1.3.3 plus the audit logging of #216) | A version delete the storage refuses (Object Lock, legal hold, policy) answers 403 with the reason instead of 500 with the raw S3 error. |

Green run: https://github.com/ConductionNL/archiefmeta/actions/runs/50465998118 (19 December 2026). Workflow `.github/workflows/upstream-fixes.yml`, script `tests/Upstream/verify.sh`.

## Setup

| Component | Value |
|---|---|
| Nextcloud | server `stable35` `5ca0a1da2140831acc4095e09dfb205b0713f6fc` (35.0.4), PHP 8.3, SQLite, primary object storage on MinIO |
| files_versions_s3 | `2e005957f1e9e34b046f544e023de185f6c18bca` (1.3.3 plus #216) |
| MinIO | `bitnamilegacy/minio:2025.4.22` (RELEASE.2025-04-22T22-12-26Z) |
| Buckets | `nc-primary` (Object Lock, primary storage), `nc-deny` (mount `/refusing`, its account may not `s3:DeleteObject` under `refused/*`), `nc-plain` (mount `/plain`, no deny) |
| Accounts | Nextcloud's account may do everything on its buckets except `s3:BypassGovernanceRetention`. Credentials are test values of the throwaway CI service. |
| Apps | files_external, files_versions, files_versions_s3, admin_audit on; files_trashbin off for cases 1-4, so the folder delete is the storage's own `rmdir` and not a cross-storage move to the trash bin; files_trashbin on for cases 1t and 2t (a separate run per variant) |

The patches were applied to the code only (`apps/files_external/lib/` and the app's `lib/`). The patch's server unit test file is not needed in the container.

## Results

| Case | Stock | Patched |
|---|---|---|
| 1. Folder delete refused by the storage (scenario G) | **204**. All 4 objects stay. The folder and files get new ids in the same request (12-15 became 16-19). Nothing logged. | **403**. All 4 objects stay. The original ids 12-15 stay in the filecache. One error per refused key: `Failed to delete refused/a.txt from bucket nc-deny: AccessDenied Access Denied.` (4 lines: the marker `refused/` and the three files). |
| 2. Control: folder delete without the deny | 204, objects gone, filecache rows gone | 204, objects gone, filecache rows gone |
| 1t. Case 1 with the trash bin on | **204**. All 4 objects stay on the mount. The folder and files get new ids in the same request (12-15 became 20-23). Nothing in the trash (WebDAV trash empty, no `files_trashbin/files/refused*` rows). Logged: `trash move failed, removing trash metadata and payload`, no refused key. | **403**. All 4 objects stay. The original ids 12-15 stay. Nothing in the trash (WebDAV trash empty, no trash rows on primary storage). Logged: `trash move failed, removing trash metadata and payload`, and each refused key three times in the one request (12 lines `Failed to delete refused/... AccessDenied`). |
| 2t. Control: case 2 with the trash bin on | 204, objects gone from the mount, the folder in the trash with its files (`normal.d...`, the original ids 24-27) | 204, objects gone from the mount, the folder in the trash with its files (`normal.d...`, the original ids 20-23) |
| 3. Delete of a version under GOVERNANCE default retention | **500**, body `S3Exception` with the full request URL including the storage endpoint, and `InvalidRequest (client): Object is WORM protected and cannot be overwritten`. Version kept. | **403** `This version is protected by the storage until December 20, 2026`. Version kept. No audit event. No endpoint in the body. A warning `The storage refused to delete version ... of urn:oid:20` in the log. |
| 3b. Delete of a version under legal hold | **500**, same raw S3 error with the endpoint URL. Version kept. | **403** `This version is under legal hold and cannot be deleted`. Version kept. No audit event. No endpoint in the body. |
| 4. Control: delete of an unlocked version | 204, version gone, audit `Version 32e359db-... of file 26 was deleted` | 204, version gone, audit `Version 0a29081f-... of file 22 was deleted` |

Every expectation of the lane held. No defect found in either patch.

With the trash bin on (1t), the patched behaviour is the expected one: the refusal is not reported as success, the objects stay, the files keep their original ids and nothing half-deleted is left in the trash. files_trashbin already removes its copy when the move fails; on stock that failure is then swallowed and the request still answers 204 with new ids, so the fix belongs in the same AmazonS3 change and none is needed in files_trashbin. The refused keys are logged three times in one request because the delete on the mount is attempted three times; harmless, noted for the upstream discussion. Run: workflow Upstream fixes, run 50468966504 on `02dfacd`, all six jobs green.

One observation, not a defect of the patch: in case 1 the patched 403 carries no message. That is the existing behaviour of a failed `rmdir` (the same bare 403 as scenario F in [S3 Object Lock deletes](./s3-object-lock-deletes.md)); the reason is in the log.

## Unit tests

| Suite | Base | Result |
|---|---|---|
| `apps/files_external/tests/Storage/Amazons3BatchDeleteTest.php` with the server patch | server master `baba8aa3ff572d8beca0728ba9138790a6f39141`, PHPUnit 11.5.58 | OK (2 tests, 7 assertions): `Rmdir fails when storage refuses a key`, `Rmdir succeeds without errors` |
| files_versions_s3 suite, stock (baseline) | files_versions_s3 master `2e00595` on server stable35, PHPUnit 9.6.34 | OK, 11 tests, 11 assertions, 6 skipped |
| files_versions_s3 suite, patched | same | OK, 19 tests, 35 assertions, 6 skipped. The 8 new `S3VersionProviderDelete` tests pass. |

The 6 skipped tests are the same on stock and patched: they need a configured S3 primary storage in the test environment. files_versions_s3 supports Nextcloud 33-35 and tests with PHPUnit 9, so its suite runs on server stable35; server master (36) refuses to enable the app.

## Raw output, stock

Nextcloud 35.0.4, files_versions_s3 1.3.3, trash bin off, admin_audit on.

### Case 1: folder delete refused by the storage (scenario G)
Mount `/refusing` on `nc-deny`; its account may not `s3:DeleteObject` under `refused/*`.

Before, file ids (WebDAV):
```text
admin/refusing/refused/ 12
admin/refusing/refused/a.txt 13
admin/refusing/refused/b.txt 14
admin/refusing/refused/c.txt 15
```
Bucket `nc-deny` before:
```text
refused/
refused/a.txt
refused/b.txt
refused/c.txt
```
`DELETE /remote.php/dav/files/admin/refusing/refused` -> HTTP 204

filecache right after the DELETE:
```text
16 refused
17 refused/a.txt
18 refused/b.txt
19 refused/c.txt
```
File ids after (WebDAV PROPFIND):
```text
admin/refusing/refused/ 16
admin/refusing/refused/a.txt 17
admin/refusing/refused/b.txt 18
admin/refusing/refused/c.txt 19
```
Bucket `nc-deny` after:
```text
refused/
refused/a.txt
refused/b.txt
refused/c.txt
```
case 1: ids before [12 13 14 15 ], after [16 17 18 19 ], objects left under refused/: 4

Log lines naming a refused key:
```text
(none)
```
PASS: 1 stock: 204, objects remain, the files got new ids

### Case 2: control, the same folder delete on a bucket without a deny

Before, file ids (WebDAV):
```text
admin/plain/normal/ 20
admin/plain/normal/a.txt 21
admin/plain/normal/b.txt 22
admin/plain/normal/c.txt 23
```
Bucket `nc-plain` before:
```text
normal/
normal/a.txt
normal/b.txt
normal/c.txt
```
`DELETE /remote.php/dav/files/admin/plain/normal` -> HTTP 204

filecache right after the DELETE:
```text

```
File ids after (WebDAV PROPFIND):
```text
PROPFIND plain/normal -> HTTP 404
```
Bucket `nc-plain` after:
```text
None
```
case 2: ids before [20 21 22 23 ], after [plain/normal ], objects left under normal/: 0

PASS: 2 stock: 204 and the objects are gone

### Case 3: delete of a locked version (primary storage, files_versions_s3)
Bucket default retention: GOVERNANCE 1 day.
```text
{
    "ObjectLockConfiguration": {
        "ObjectLockEnabled": "Enabled",
        "Rule": {
            "DefaultRetention": {
                "Mode": "GOVERNANCE",
                "Days": 1
            }
        }
    }
}
```
`locked.txt` file id 24, object `urn:oid:24`. S3 versions (id, latest):
```text
c45e20dc-0c12-4981-ae22-2be8106f8566	True
ef40562b-37f9-4b83-9f31-4d159e73283a	False
```
Versions Nextcloud lists: ef40562b-37f9-4b83-9f31-4d159e73283a 
```text
{
    "Retention": {
        "Mode": "GOVERNANCE",
        "RetainUntilDate": "2026-12-20T08:36:50.222000+00:00"
    }
}
```
`DELETE /remote.php/dav/versions/admin/versions/24/ef40562b-37f9-4b83-9f31-4d159e73283a` -> HTTP 500
```text
<?xml version="1.0" encoding="utf-8"?>
<d:error xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns">
  <s:exception>Aws\S3\Exception\S3Exception</s:exception>
  <s:message>Error executing "DeleteObject" on "http://127.0.0.1:9000/nc-primary/urn%3Aoid%3A24?versionId=ef40562b-37f9-4b83-9f31-4d159e73283a"; AWS HTTP error:
InvalidRequest (client): Object is WORM protected and cannot be overwritten</s:message>
</d:error>
```
Version still in the bucket afterwards:
```text
c45e20dc-0c12-4981-ae22-2be8106f8566	True
ef40562b-37f9-4b83-9f31-4d159e73283a	False
```
Audit lines for this version: 0

PASS: 3 stock: 500

#### Case 3b: version under legal hold
Versions Nextcloud lists: dda7ebfe-90ba-4e9c-9ecf-5ba6163e9e12 
```text
{
    "LegalHold": {
        "Status": "ON"
    }
}
```
`DELETE /remote.php/dav/versions/admin/versions/25/dda7ebfe-90ba-4e9c-9ecf-5ba6163e9e12` -> HTTP 500
```text
<?xml version="1.0" encoding="utf-8"?>
<d:error xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns">
  <s:exception>Aws\S3\Exception\S3Exception</s:exception>
  <s:message>Error executing "DeleteObject" on "http://127.0.0.1:9000/nc-primary/urn%3Aoid%3A25?versionId=dda7ebfe-90ba-4e9c-9ecf-5ba6163e9e12"; AWS HTTP error:
InvalidRequest (client): Object is WORM protected and cannot be overwritten</s:message>
</d:error>
```
Version still in the bucket afterwards:
```text
3b635b62-a83e-4201-a229-02327e460542	True
dda7ebfe-90ba-4e9c-9ecf-5ba6163e9e12	False
```
PASS: 3b stock: refused with a server error, version kept

### Case 4: control, delete of an unlocked version
Versions Nextcloud lists: 32e359db-1861-4004-b73f-3db88af93306 
S3 versions before:
```text
7dce63a7-f375-441c-98b0-7ceee70fbe5f	True
32e359db-1861-4004-b73f-3db88af93306	False
```
`DELETE /remote.php/dav/versions/admin/versions/26/32e359db-1861-4004-b73f-3db88af93306` -> HTTP 204
S3 versions after:
```text
7dce63a7-f375-441c-98b0-7ceee70fbe5f	True
```
Audit lines:
```text
Version 32e359db-1861-4004-b73f-3db88af93306 of file 26 was deleted
```
PASS: 4 stock: 204, version gone, audit event present

### Warnings and errors logged by files_versions_s3 and files_external
```text

```
Result (stock): 5 passed, 0 failed

## Raw output, patched

Nextcloud 35.0.4, files_versions_s3 1.3.3, trash bin off, admin_audit on.

### Case 1: folder delete refused by the storage (scenario G)
Mount `/refusing` on `nc-deny`; its account may not `s3:DeleteObject` under `refused/*`.

Before, file ids (WebDAV):
```text
admin/refusing/refused/ 12
admin/refusing/refused/a.txt 13
admin/refusing/refused/b.txt 14
admin/refusing/refused/c.txt 15
```
Bucket `nc-deny` before:
```text
refused/
refused/a.txt
refused/b.txt
refused/c.txt
```
`DELETE /remote.php/dav/files/admin/refusing/refused` -> HTTP 403

filecache right after the DELETE:
```text
12 refused
13 refused/a.txt
14 refused/b.txt
15 refused/c.txt
```
File ids after (WebDAV PROPFIND):
```text
admin/refusing/refused/ 12
admin/refusing/refused/a.txt 13
admin/refusing/refused/b.txt 14
admin/refusing/refused/c.txt 15
```
Bucket `nc-deny` after:
```text
refused/
refused/a.txt
refused/b.txt
refused/c.txt
```
case 1: ids before [12 13 14 15 ], after [12 13 14 15 ], objects left under refused/: 4

Log lines naming a refused key:
```text
Failed to delete refused/ from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/a.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/b.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/c.txt from bucket nc-deny: AccessDenied Access Denied.
```
PASS: 1 patched: refused (not 204), objects remain, original ids, one log line per refused key

### Case 2: control, the same folder delete on a bucket without a deny

Before, file ids (WebDAV):
```text
admin/plain/normal/ 16
admin/plain/normal/a.txt 17
admin/plain/normal/b.txt 18
admin/plain/normal/c.txt 19
```
Bucket `nc-plain` before:
```text
normal/
normal/a.txt
normal/b.txt
normal/c.txt
```
`DELETE /remote.php/dav/files/admin/plain/normal` -> HTTP 204

filecache right after the DELETE:
```text

```
File ids after (WebDAV PROPFIND):
```text
PROPFIND plain/normal -> HTTP 404
```
Bucket `nc-plain` after:
```text
None
```
case 2: ids before [16 17 18 19 ], after [plain/normal ], objects left under normal/: 0

PASS: 2 patched: 204 and the objects are gone

### Case 3: delete of a locked version (primary storage, files_versions_s3)
Bucket default retention: GOVERNANCE 1 day.
```text
{
    "ObjectLockConfiguration": {
        "ObjectLockEnabled": "Enabled",
        "Rule": {
            "DefaultRetention": {
                "Mode": "GOVERNANCE",
                "Days": 1
            }
        }
    }
}
```
`locked.txt` file id 20, object `urn:oid:20`. S3 versions (id, latest):
```text
4a30b2dd-7c64-4038-b0fa-6133168617cc	True
f974f9da-2eab-45a3-a77d-8eafec97d6ed	False
```
Versions Nextcloud lists: f974f9da-2eab-45a3-a77d-8eafec97d6ed 
```text
{
    "Retention": {
        "Mode": "GOVERNANCE",
        "RetainUntilDate": "2026-12-20T08:36:47.070000+00:00"
    }
}
```
`DELETE /remote.php/dav/versions/admin/versions/20/f974f9da-2eab-45a3-a77d-8eafec97d6ed` -> HTTP 403
```text
<?xml version="1.0" encoding="utf-8"?>
<d:error xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns" xmlns:o="http://owncloud.org/ns">
  <s:exception>OCA\DAV\Connector\Sabre\Exception\Forbidden</s:exception>
  <s:message>This version is protected by the storage until December 20, 2026</s:message>
  <o:retry xmlns:o="o:">false</o:retry>
  <o:reason xmlns:o="o:">This version is protected by the storage until December 20, 2026</o:reason>
</d:error>
```
Version still in the bucket afterwards:
```text
4a30b2dd-7c64-4038-b0fa-6133168617cc	True
f974f9da-2eab-45a3-a77d-8eafec97d6ed	False
```
Audit lines for this version: 0

PASS: 3 patched: 403 with the retention date, version kept, no audit event, no endpoint in the body

#### Case 3b: version under legal hold
Versions Nextcloud lists: f8ff8abd-9633-4966-a862-0a0101577c5d 
```text
{
    "LegalHold": {
        "Status": "ON"
    }
}
```
`DELETE /remote.php/dav/versions/admin/versions/21/f8ff8abd-9633-4966-a862-0a0101577c5d` -> HTTP 403
```text
<?xml version="1.0" encoding="utf-8"?>
<d:error xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns" xmlns:o="http://owncloud.org/ns">
  <s:exception>OCA\DAV\Connector\Sabre\Exception\Forbidden</s:exception>
  <s:message>This version is under legal hold and cannot be deleted</s:message>
  <o:retry xmlns:o="o:">false</o:retry>
  <o:reason xmlns:o="o:">This version is under legal hold and cannot be deleted</o:reason>
</d:error>
```
Version still in the bucket afterwards:
```text
ff58bd47-f8da-4d85-8299-cdc3ec485ee8	True
f8ff8abd-9633-4966-a862-0a0101577c5d	False
```
PASS: 3b patched: 403 with the legal hold message, version kept, no endpoint in the body

### Case 4: control, delete of an unlocked version
Versions Nextcloud lists: 0a29081f-4f73-4bbb-82f2-e5161ee07b4f 
S3 versions before:
```text
ebe5ab06-dd0f-4ce8-a136-9e06d0536a3f	True
0a29081f-4f73-4bbb-82f2-e5161ee07b4f	False
```
`DELETE /remote.php/dav/versions/admin/versions/22/0a29081f-4f73-4bbb-82f2-e5161ee07b4f` -> HTTP 204
S3 versions after:
```text
ebe5ab06-dd0f-4ce8-a136-9e06d0536a3f	True
```
Audit lines:
```text
Version 0a29081f-4f73-4bbb-82f2-e5161ee07b4f of file 22 was deleted
```
PASS: 4 patched: 204, version gone, audit event present

### Warnings and errors logged by files_versions_s3 and files_external
```text
3 files_external Failed to delete refused/ from bucket nc-deny: AccessDenied Access Denied.
3 files_external Failed to delete refused/a.txt from bucket nc-deny: AccessDenied Access Denied.
3 files_external Failed to delete refused/b.txt from bucket nc-deny: AccessDenied Access Denied.
3 files_external Failed to delete refused/c.txt from bucket nc-deny: AccessDenied Access Denied.
2 files_versions_s3 The storage refused to delete version f974f9da-2eab-45a3-a77d-8eafec97d6ed of urn:oid:20
2 files_versions_s3 The storage refused to delete version f8ff8abd-9633-4966-a862-0a0101577c5d of urn:oid:21
```
Result (patched): 5 passed, 0 failed

## Raw output, stock, trash bin on

Nextcloud 35.0.4, files_versions_s3 1.3.3, trash bin on, admin_audit on.

### Case 1t: folder delete refused by the storage, trash bin on
Mount `/refusing` on `nc-deny`; its account may not `s3:DeleteObject` under `refused/*`. With files_trashbin on, the delete is a move into the trash on primary storage: copy, then delete on the mount.

Before, file ids (WebDAV):
```text
admin/refusing/refused/ 12
admin/refusing/refused/a.txt 13
admin/refusing/refused/b.txt 14
admin/refusing/refused/c.txt 15
```
Bucket `nc-deny` before:
```text
refused/
refused/a.txt
refused/b.txt
refused/c.txt
```
`DELETE /remote.php/dav/files/admin/refusing/refused` -> HTTP 204

filecache right after the DELETE:
```text
20 refused
21 refused/a.txt
22 refused/b.txt
23 refused/c.txt
```
File ids after (WebDAV PROPFIND):
```text
admin/refusing/refused/ 20
admin/refusing/refused/a.txt 21
admin/refusing/refused/b.txt 22
admin/refusing/refused/c.txt 23
```
Bucket `nc-deny` after:
```text
refused/
refused/a.txt
refused/b.txt
refused/c.txt
```
case 1t: ids before [12 13 14 15 ], after [20 21 22 23 ], objects left under refused/: 4

Trash after the DELETE (WebDAV `trashbin/admin/trash`, name and file id):
```text
(empty)
```
Trash rows on primary storage (filecache `files_trashbin/files/refused*`):
```text
(none)
```
Log lines naming a refused key:
```text
(none)
```
Log lines about the trash move:
```text
trash move failed, removing trash metadata and payload
```
case 1t: in the trash: 0 folder entr(y/ies), 0 file row(s) on primary storage

PASS: 1t stock: 204 while the objects remain on the mount (the refusal is reported as success)

### Case 2t: control, the same folder delete on a bucket without a deny, trash bin on

Before, file ids (WebDAV):
```text
admin/plain/normal/ 24
admin/plain/normal/a.txt 25
admin/plain/normal/b.txt 26
admin/plain/normal/c.txt 27
```
Bucket `nc-plain` before:
```text
normal/
normal/a.txt
normal/b.txt
normal/c.txt
```
`DELETE /remote.php/dav/files/admin/plain/normal` -> HTTP 204

filecache right after the DELETE:
```text

```
File ids after (WebDAV PROPFIND):
```text
PROPFIND plain/normal -> HTTP 404
```
Bucket `nc-plain` after:
```text
None
```
case 2t: ids before [24 25 26 27 ], after [plain/normal ], objects left under normal/: 0

Trash after the DELETE (WebDAV `trashbin/admin/trash`, name and file id):
```text
normal.d1797671373 24
```
Trash rows on primary storage (filecache `files_trashbin/files/normal*`):
```text
24 object::user:admin files_trashbin/files/normal.d1797671373
25 object::user:admin files_trashbin/files/normal.d1797671373/a.txt
26 object::user:admin files_trashbin/files/normal.d1797671373/b.txt
27 object::user:admin files_trashbin/files/normal.d1797671373/c.txt
```
PASS: 2t stock: 204, the objects are gone from the mount, the folder is in the trash

Result (stock, trash bin on): 2 passed, 0 failed

## Raw output, patched, trash bin on

Nextcloud 35.0.4, files_versions_s3 1.3.3, trash bin on, admin_audit on.

### Case 1t: folder delete refused by the storage, trash bin on
Mount `/refusing` on `nc-deny`; its account may not `s3:DeleteObject` under `refused/*`. With files_trashbin on, the delete is a move into the trash on primary storage: copy, then delete on the mount.

Before, file ids (WebDAV):
```text
admin/refusing/refused/ 12
admin/refusing/refused/a.txt 13
admin/refusing/refused/b.txt 14
admin/refusing/refused/c.txt 15
```
Bucket `nc-deny` before:
```text
refused/
refused/a.txt
refused/b.txt
refused/c.txt
```
`DELETE /remote.php/dav/files/admin/refusing/refused` -> HTTP 403

filecache right after the DELETE:
```text
12 refused
13 refused/a.txt
14 refused/b.txt
15 refused/c.txt
```
File ids after (WebDAV PROPFIND):
```text
admin/refusing/refused/ 12
admin/refusing/refused/a.txt 13
admin/refusing/refused/b.txt 14
admin/refusing/refused/c.txt 15
```
Bucket `nc-deny` after:
```text
refused/
refused/a.txt
refused/b.txt
refused/c.txt
```
case 1t: ids before [12 13 14 15 ], after [12 13 14 15 ], objects left under refused/: 4

Trash after the DELETE (WebDAV `trashbin/admin/trash`, name and file id):
```text
(empty)
```
Trash rows on primary storage (filecache `files_trashbin/files/refused*`):
```text
(none)
```
Log lines naming a refused key:
```text
Failed to delete refused/ from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/a.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/b.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/c.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/ from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/a.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/b.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/c.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/ from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/a.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/b.txt from bucket nc-deny: AccessDenied Access Denied.
Failed to delete refused/c.txt from bucket nc-deny: AccessDenied Access Denied.
```
Log lines about the trash move:
```text
trash move failed, removing trash metadata and payload
```
case 1t: in the trash: 0 folder entr(y/ies), 0 file row(s) on primary storage

PASS: 1t patched: refused (not 204), objects remain, original ids, nothing of the folder left in the trash

### Case 2t: control, the same folder delete on a bucket without a deny, trash bin on

Before, file ids (WebDAV):
```text
admin/plain/normal/ 20
admin/plain/normal/a.txt 21
admin/plain/normal/b.txt 22
admin/plain/normal/c.txt 23
```
Bucket `nc-plain` before:
```text
normal/
normal/a.txt
normal/b.txt
normal/c.txt
```
`DELETE /remote.php/dav/files/admin/plain/normal` -> HTTP 204

filecache right after the DELETE:
```text

```
File ids after (WebDAV PROPFIND):
```text
PROPFIND plain/normal -> HTTP 404
```
Bucket `nc-plain` after:
```text
None
```
case 2t: ids before [20 21 22 23 ], after [plain/normal ], objects left under normal/: 0

Trash after the DELETE (WebDAV `trashbin/admin/trash`, name and file id):
```text
normal.d1797671409 20
```
Trash rows on primary storage (filecache `files_trashbin/files/normal*`):
```text
20 object::user:admin files_trashbin/files/normal.d1797671409
21 object::user:admin files_trashbin/files/normal.d1797671409/a.txt
22 object::user:admin files_trashbin/files/normal.d1797671409/b.txt
23 object::user:admin files_trashbin/files/normal.d1797671409/c.txt
```
PASS: 2t patched: 204, the objects are gone from the mount, the folder is in the trash

Result (patched, trash bin on): 2 passed, 0 failed
