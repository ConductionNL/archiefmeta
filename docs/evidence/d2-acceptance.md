---
title: D2 acceptance
sidebar_position: 5
description: Nextcloud honours the storage lock (S3 Object Lock) and carries out a registered destruction decision, 8 of 8 checks passed on Nextcloud 34 and 35.
---

<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

Evidence for deliverable D2 ([design, Dutch](../project/d2-ontwerp.mdx); [admin guide](../guide/storage-lock.md)). Both acceptance scenarios run automatically in the GitHub Actions workflow `.github/workflows/d2-acceptance.yml` with `tests/Integration/d2-acceptance.sh`.

## Setup

- A real Nextcloud from the `stable34` and `stable35` server branches (the run below reports 35.0.4; the stable34 job passed the same 8 checks), SQLite, PHP 8.3, the trash bin and files_external enabled, `storage_lock_enabled` on.
- MinIO `bitnamilegacy/minio:2025.4.22` (RELEASE.2025-04-22T22-12-26Z, the build of [S3 Object Lock deletes](./s3-object-lock-deletes.md)), two buckets with Object Lock: `nc-primary` as primary object storage and `nc-external` as the S3 external mount `/archive`.
- Two storage accounts. Nextcloud's own account may do everything on the buckets except `s3:BypassGovernanceRetention`, which is explicitly denied. The destruction account may list versions, read retention and legal hold, delete versions and bypass GOVERNANCE retention. Credentials are throwaway values of the test container and are not shown here.
- Locks are set with the aws CLI (`put-object-retention`, `put-object-legal-hold`), retain-until `2031-03-01T00:00:00Z`. Bucket listings are `list-object-versions` for the object's key.
- WebDAV as the user `admin` with curl. Statuses and messages are as Nextcloud returned them.

Green run: [https://github.com/ConductionNL/archiefmeta/actions/runs/49835085013](https://github.com/ConductionNL/archiefmeta/actions/runs/49835085013) (both jobs passed). The full evidence is in the job summary and in the `d2-evidence-stable34` and `d2-evidence-stable35` artifacts.

## Result

| Check | Result |
|---|---|
| 1a. Primary storage, GOVERNANCE: delete refused with 403 and the date, no delete marker | pass |
| 1b. Primary storage, legal hold: delete refused | pass |
| 1c. Folder with one locked object: delete refused, nothing in it deleted | pass |
| 1d. Unlocked file: deleted with 204, as before | pass |
| 1e. External mount, COMPLIANCE: delete and rename refused, object untouched | pass |
| 2a. Destruction decision, GOVERNANCE: every version deleted, file gone from Nextcloud | pass |
| 2b. Destruction decision, COMPLIANCE: refused with the retain-until date | pass |
| 2c. Destruction decision, legal hold: refused | pass |

## Run output

The output of the stable35 job, unchanged apart from the heading levels.

Nextcloud 35.0.4, archiefmeta 0.3.0, storage_lock_enabled=1

### Scenario 1: a deletion during a retention period is refused

#### 1a. File on primary object storage, GOVERNANCE retention
Object `urn:oid:11` in `nc-primary` locked GOVERNANCE until 2031-03-01T00:00:00Z. Before:
```text
{
    "Versions": [
        {
            "Key": "urn:oid:11",
            "VersionId": "3b219136-1a84-4431-b26d-ac3c5f10924c",
            "IsLatest": true
        }
    ],
    "DeleteMarkers": null
}
```
`DELETE /remote.php/dav/files/admin/locked-governance.txt` -> HTTP 403, message: locked-governance.txt is protected by the storage until March 1, 2031 and cannot be deleted
```text
{
    "Versions": [
        {
            "Key": "urn:oid:11",
            "VersionId": "3b219136-1a84-4431-b26d-ac3c5f10924c",
            "IsLatest": true
        }
    ],
    "DeleteMarkers": null
}
```
PASS: 1a refused with 403 and the date, no delete marker, file still in Nextcloud

#### 1b. File on primary object storage, legal hold
`DELETE held.txt` -> HTTP 403, message: held.txt is under legal hold and cannot be deleted
PASS: 1b refused under legal hold

#### 1c. Folder with one locked object among others
`DELETE dossier` -> HTTP 403, message: locked.txt is protected by the storage until March 1, 2031 and cannot be deleted
```text
{
    "Versions": [
        {
            "Key": "urn:oid:14",
            "VersionId": "e69e74f9-54d4-470f-9591-a4e9c489e148",
            "IsLatest": true
        }
    ],
    "DeleteMarkers": null
}
{
    "Versions": [
        {
            "Key": "urn:oid:15",
            "VersionId": "d40ab448-cd2d-41b1-86e2-9def485a28d9",
            "IsLatest": true
        }
    ],
    "DeleteMarkers": null
}
```
PASS: 1c folder refused, nothing in it deleted

#### 1d. Unlocked file behaves exactly as before
`DELETE unlocked.txt` -> HTTP 204
PASS: 1d unlocked file deleted with 204

#### 1e. S3 external mount, COMPLIANCE retention: delete and rename
Before:
```text
{
    "Versions": [
        {
            "Key": "compliance.txt",
            "VersionId": "2b9ca78b-40ef-44ac-8a1b-f2050ee167b2",
            "IsLatest": true
        }
    ],
    "DeleteMarkers": null
}
```
`DELETE archive/compliance.txt` -> HTTP 403, message: compliance.txt is protected by the storage until March 1, 2031 and cannot be deleted
`MOVE archive/compliance.txt -> renamed.txt` -> HTTP 403, message: compliance.txt is protected by the storage until March 1, 2031 and cannot be deleted
```text
{
    "Versions": [
        {
            "Key": "compliance.txt",
            "VersionId": "2b9ca78b-40ef-44ac-8a1b-f2050ee167b2",
            "IsLatest": true
        }
    ],
    "DeleteMarkers": null
}
```
PASS: 1e external mount refuses delete and rename, object untouched

#### Log lines (scenario 1)
```text
archiefmeta deletion-refused: locked-governance.txt is protected by the storage until March 1, 2031 and cannot be deleted {"event":"deletion-refused","recordId":"01a27f81-8ec9-7e4d-b20b-aa55e58c6de4","path":"files/locked-governance.txt","requestedPath":"files/locked-governance.txt","operation":"delete","storage":"object::user:admin","user":"admin","fileId":11,"error":null,"mode":"GOVERNANCE","retainUntil":"2031-03-01T00:00:00Z","legalHold":false,"versionId":null}
archiefmeta deletion-refused: held.txt is under legal hold and cannot be deleted {"event":"deletion-refused","recordId":"01a27f81-9c75-772a-b4e1-2518d82e6dcc","path":"files/held.txt","requestedPath":"files/held.txt","operation":"delete","storage":"object::user:admin","user":"admin","fileId":12,"error":null,"mode":null,"retainUntil":null,"legalHold":true,"versionId":null}
archiefmeta deletion-refused: locked.txt is protected by the storage until March 1, 2031 and cannot be deleted {"event":"deletion-refused","recordId":"01a27f81-a3fa-76f7-9d81-69c1e77d4650","path":"files/dossier/locked.txt","requestedPath":"files/dossier","operation":"delete","storage":"object::user:admin","user":"admin","fileId":15,"error":null,"mode":"GOVERNANCE","retainUntil":"2031-03-01T00:00:00Z","legalHold":false,"versionId":null}
archiefmeta deletion-refused: compliance.txt is protected by the storage until March 1, 2031 and cannot be deleted {"event":"deletion-refused","recordId":"01a27f81-b603-76c4-8c26-87170197fe67","path":"compliance.txt","requestedPath":"compliance.txt","operation":"delete","storage":"amazon::external::f3d860eaf146d5fb3f24142cd94ca4cf","user":"admin","fileId":21,"error":null,"mode":"COMPLIANCE","retainUntil":"2031-03-01T00:00:00Z","legalHold":false,"versionId":null}
archiefmeta deletion-refused: compliance.txt is protected by the storage until March 1, 2031 and cannot be deleted {"event":"deletion-refused","recordId":"01a27f81-b603-76c4-8c26-87170197fe67","path":"compliance.txt","requestedPath":"compliance.txt","operation":"rename","storage":"amazon::external::f3d860eaf146d5fb3f24142cd94ca4cf","user":"admin","fileId":21,"error":null,"mode":"COMPLIANCE","retainUntil":"2031-03-01T00:00:00Z","legalHold":false,"versionId":null}
```
### Scenario 2: a deletion after a registered destruction decision is carried out

#### 2a. GOVERNANCE retention, destruction decision carried out
Record `01a27f81-c450-7538-98e1-238f6111a58a`, object `urn:oid:22`. Before:
```text
{
    "Versions": [
        {
            "Key": "urn:oid:22",
            "VersionId": "a167f340-873f-4ac2-8ef8-d9f357156e1f",
            "IsLatest": true
        },
        {
            "Key": "urn:oid:22",
            "VersionId": "df668057-fbef-467d-ad6b-852779e0c6bc",
            "IsLatest": false
        }
    ],
    "DeleteMarkers": null
}
```
```text
$ occ archiefmeta:destruction:register VB-2026-001 --date=2026-12-01 --decided-by='Gemeentesecretaris' 01a27f81-c450-7538-98e1-238f6111a58a
Registered destruction decision VB-2026-001 for 1 record(s)
```
```text
$ occ archiefmeta:destruction:execute VB-2026-001
01a27f81-c450-7538-98e1-238f6111a58a  destroyed  every version of the object is deleted (2 versions deleted)
(exit 0)
```
After:
```text
{
    "Versions": null,
    "DeleteMarkers": null
}
```
PASS: 2a destroyed: every version gone from the bucket, file gone from Nextcloud

#### 2b. COMPLIANCE retention: destruction refused
```text
$ occ archiefmeta:destruction:execute VB-2026-002
01a27f81-d67b-7e2e-912d-25efb07008a2  refused  the object is in COMPLIANCE mode until 2031-03-01T00:00:00Z (0 versions deleted)
(exit 1)
```
```text
{
    "Versions": [
        {
            "Key": "urn:oid:26",
            "VersionId": "caad5f38-c4ed-429e-b74e-d3c8eece850d",
            "IsLatest": true
        }
    ],
    "DeleteMarkers": null
}
```
PASS: 2b refused with the retain-until date, object and file kept

#### 2c. Legal hold: destruction refused
```text
$ occ archiefmeta:destruction:execute VB-2026-003
01a27f81-e44b-7134-8975-5e3154b6bc39  refused  the object is under legal hold (0 versions deleted)
(exit 1)
```
PASS: 2c refused under legal hold, file kept

#### Registered decisions (read-only listing)
```text
VB-2026-001  2026-12-01  Gemeentesecretaris  1 record(s)  carried out 2026-12-16T15:39:03+00:00
VB-2026-002  2026-12-02  Gemeentesecretaris  1 record(s)  carried out 2026-12-16T15:39:06+00:00
VB-2026-003  2026-12-03  Gemeentesecretaris  1 record(s)  carried out 2026-12-16T15:39:10+00:00
```
#### Log lines (scenario 2)
```text
archiefmeta destruction-decision-registered: destruction decision VB-2026-001 registered {"event":"destruction-decision-registered","decision":"VB-2026-001","decidedOn":"2026-12-01","decidedBy":"Gemeentesecretaris","recordIds":["01a27f81-c450-7538-98e1-238f6111a58a"],"user":"admin"}
archiefmeta destruction-carried-out: every version of the object is deleted {"event":"destruction-carried-out","recordId":"01a27f81-c450-7538-98e1-238f6111a58a","decision":"VB-2026-001","user":"admin","path":"/admin/files/destroy-me.txt","storage":"object::user:admin","bucket":"nc-primary","key":"urn:oid:22","versionsDeleted":2}
archiefmeta destruction-decision-registered: destruction decision VB-2026-002 registered {"event":"destruction-decision-registered","decision":"VB-2026-002","decidedOn":"2026-12-02","decidedBy":"Gemeentesecretaris","recordIds":["01a27f81-d67b-7e2e-912d-25efb07008a2"],"user":"occ"}
archiefmeta destruction-refused: the object is in COMPLIANCE mode until 2031-03-01T00:00:00Z {"event":"destruction-refused","recordId":"01a27f81-d67b-7e2e-912d-25efb07008a2","decision":"VB-2026-002","user":"admin","path":"/admin/files/compliance-record.txt","storage":"object::user:admin","bucket":"nc-primary","key":"urn:oid:26","mode":"COMPLIANCE","retainUntil":"2031-03-01T00:00:00Z","legalHold":false,"versionId":"caad5f38-c4ed-429e-b74e-d3c8eece850d"}
archiefmeta destruction-decision-registered: destruction decision VB-2026-003 registered {"event":"destruction-decision-registered","decision":"VB-2026-003","decidedOn":"2026-12-03","decidedBy":"Gemeentesecretaris","recordIds":["01a27f81-e44b-7134-8975-5e3154b6bc39"],"user":"occ"}
archiefmeta destruction-refused: the object is under legal hold {"event":"destruction-refused","recordId":"01a27f81-e44b-7134-8975-5e3154b6bc39","decision":"VB-2026-003","user":"admin","path":"/admin/files/held-record.txt","storage":"object::user:admin","bucket":"nc-primary","key":"urn:oid:27","mode":null,"retainUntil":null,"legalHold":true,"versionId":"fb7309b0-13bb-4422-a1c6-8c7bec757364"}
```
### Result: 8 passed, 0 failed
