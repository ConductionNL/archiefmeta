---
title: Storage lock and destruction
sidebar_position: 5
description: Let Nextcloud honour an S3 Object Lock, and carry out a registered destruction decision.
---

<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

Nextcloud deletes on S3 without a version ID. On a bucket with Object Lock that writes a delete marker, so the storage never refuses and Nextcloud reports success while the bytes stay. With this feature on, Nextcloud asks the storage first and refuses the deletion with the reason.

The storage holds the lock. Archive metadata holds no retention rules of its own: no labels, no policies.

## Turn it on

The feature is off by default.

```bash
occ config:app:set archiefmeta storage_lock_enabled --value=1 --type=boolean
```

It applies to S3 primary object storage and to S3 external storage. Other storages are not touched.

## What a user sees

A delete of a file whose current version has a retain-until date in the future, or a legal hold, is refused with HTTP 403 and a message such as:

- `report.pdf is protected by the storage until 1 March 2031 and cannot be deleted`
- `report.pdf is under legal hold and cannot be deleted`

A folder is refused when any object in it is locked, and nothing in it is deleted. The move into the trash bin is refused the same way, so no copy is made outside the lock. On an external S3 mount a rename is refused too, because S3 renames by copying and deleting. Files without a lock behave as before.

If the storage cannot be asked (for example an access error), the deletion is refused as well. A failed lookup never allows a deletion.

## Destruction after a decision

A destruction decision has a reference, a date, who took it, and the record IDs it covers.

```bash
occ archiefmeta:destruction:register VB-2026-001 --date=2026-12-01 --decided-by="Municipal secretary" <record-id> [<record-id>...]
occ archiefmeta:destruction:list
occ archiefmeta:destruction:execute VB-2026-001
```

Carrying out the decision deletes every version of each record's object, including delete markers, and removes the file from Nextcloud without a trash bin copy. It never touches more than the record IDs in the decision.

It uses a separate storage account with the right to bypass GOVERNANCE retention. Never use the account Nextcloud uses for normal file access.

```bash
occ config:app:set archiefmeta destruction_s3_endpoint --value=https://s3.example.org
occ config:app:set archiefmeta destruction_s3_region --value=us-east-1
occ config:app:set archiefmeta destruction_s3_key --value=<access key>
occ config:app:set archiefmeta destruction_s3_secret --value=<secret> --sensitive
```

That account needs `s3:ListBucketVersions`, `s3:GetObjectRetention`, `s3:GetObjectLegalHold`, `s3:DeleteObjectVersion` and `s3:BypassGovernanceRetention` on the bucket. Nextcloud's own account should be denied `s3:BypassGovernanceRetention`.

In COMPLIANCE mode before the retain-until date, or under legal hold, nobody can delete the object. The destruction of that record is refused with the reason and the date, and nothing of it is deleted.

## Logging

Every refusal, registered decision and destruction is written to the Nextcloud log, and to the audit log when admin_audit is enabled. Each line carries the record ID, path, storage, user, operation, mode, retain-until date or legal hold, and the decision reference. Log lines start with `archiefmeta deletion-refused`, `archiefmeta destruction-decision-registered`, `archiefmeta destruction-carried-out`, `archiefmeta destruction-refused` or `archiefmeta destruction-failed`.
