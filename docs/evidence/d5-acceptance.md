---
title: D5 acceptance
sidebar_position: 6
description: The durable record ID in the sidebar, a standalone resolver, and one record ID through rename, move and storage changes, on Nextcloud 34 and 35.
---

<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

Evidence for deliverable D5, the [durable record ID](../record-id.md). Criteria 2 and 3 run automatically in the GitHub Actions workflow `.github/workflows/d5-acceptance.yml` with `tests/Integration/d5-acceptance.sh`. Credentials are throwaway values of the test containers and are shown as `<redacted>`.

## Setup

- A real Nextcloud from the `stable34` and `stable35` server branches, SQLite, PHP 8.3, trash bin and files_external enabled.
- MinIO `bitnamilegacy/minio:2025.4.22` with versioning and Object Lock: `nc-primary` as primary object storage, `nc-external` as the S3 external mount `/archive`. A local external mount `/local` on the server's disk.
- The standalone resolver from `resolver/` on `http://127.0.0.1:8090`, started with `php -S`, fed by `occ archiefmeta:resolver:export`. The test sets `allow_local_remote_servers`, because Nextcloud refuses to call local addresses by default; a resolver on a public host needs no such setting.
- WebDAV as the user `admin` with curl; record IDs from `occ archiefmeta:show --json`; object tags from `aws s3api get-object-tagging`.

Green run: [https://github.com/ConductionNL/archiefmeta/actions/runs/49847769879](https://github.com/ConductionNL/archiefmeta/actions/runs/49847769879) (both jobs passed, 7 of 7 checks each, run on the final code of this deliverable). The full output is in the job summary and the `d5-evidence-stable34` and `d5-evidence-stable35` artifacts.

## Result

| Criterion | Check | Result |
|---|---|---|
| 1 | The record ID in the Archive tab of the sidebar | shown below |
| 2a | Resolver 302 to Nextcloud, Nextcloud 303 to the current file; without login Nextcloud asks to log in | pass |
| 2b | The same reference still leads to the file after it moved to other storage | pass |
| 2c | An index rebuilt from the bucket tags alone resolves the record; an unknown record is 404 | pass |
| 2d | A record whose file is gone answers 410 | pass |
| 3a | One record ID through a rename, a move and six storage changes; the S3 tag follows the object | pass |
| 3b | Every file in a folder moved across storages keeps its record ID, and the new objects carry it | pass |
| 3c | A real copy gets its own record ID | pass |

## Criterion 1: the identifier in the sidebar

The Archive tab shows the record ID as a second MDTO `identificatie`, with its source and whether it travels with the object. This part is unchanged since the [record ID live run](./record-id-live.md) of 30 November 2026.

![The Archive tab with the record ID](../screenshots/archiefmeta-record-id-kenmerk-en.png)

The same tab in the acceptance run on Nextcloud 35, taken automatically after the folder `dossier-d5` moved from primary storage to the S3 mount `/archive` (check 3b). The record ID is the one the file got at upload, and it travels with the new object as a tag:

![The Archive tab after a move across storages](../screenshots/archiefmeta-record-id-after-storage-move-en.png)

## What the run showed about Nextcloud

On both Nextcloud 34 and 35 a WebDAV `MOVE` across storages kept the file ID (the same file ID through every step of 3a and 3b). Core moves the file cache entry along with the bytes. What does not come along are the S3 object tags: the bytes land in a new object without them. That is why the app tags again after every move, also each file inside a moved folder (3b), and why the record follows a changed file ID when a move does produce one, for example on other Nextcloud versions or storage backends (covered by unit tests).

On the local mount the record ID lives only in Nextcloud (carrier `nextcloud`). It is written back as a tag as soon as the file reaches S3 again.

## Run output

The output of the stable35 job, unchanged apart from the heading levels.

Nextcloud 35.0.4, archiefmeta 0.3.0

```text
+----------+-------------+------------------------------+---------------------+------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------+---------+------------------+-------------------+
| Mount ID | Mount Point | Storage                      | Authentication Type | Configuration                                                                                                                                                                                                          | Options | Applicable Users | Applicable Groups |
+----------+-------------+------------------------------+---------------------+------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------+---------+------------------+-------------------+
| 1        | /local      | Local (server storage)       | None                | datadir: "\/home\/...-mount"                                                                                                                                                                                           |         | All              |                   |
| 2        | /archive    | S3-Compatible Object Storage | Static credentials  | bucket: "***REMOVED SENSITIVE VALUE***", hostname: "127.0.0.1", key: <redacted>, port: "9000", region: "us-east-1", secret: <redacted>, use_path_style: true, use_ssl: false |         | All              |                   |
+----------+-------------+------------------------------+---------------------+------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------+---------+------------------+-------------------+
```
### Criterion 3: the record ID survives rename, move and storage changes

Uploaded `journey.txt` to primary storage: record `01a27fb5-f034-7569-ae14-f7179cc06153`.

| Step | Path | Storage | File ID | Record ID | S3 tag | Carrier |
|---|---|---|---|---|---|---|
| upload | `journey.txt` | primary | 12 | `01a27fb5-f034-7569-ae14-f7179cc06153` | `01a27fb5-f034-7569-ae14-f7179cc06153` | s3-object-tag |
| rename (MOVE 201) | `journey-renamed.txt` | primary | 12 | `01a27fb5-f034-7569-ae14-f7179cc06153` | `01a27fb5-f034-7569-ae14-f7179cc06153` | s3-object-tag |
| move into a folder (MOVE 201) | `trip/journey.txt` | primary | 12 | `01a27fb5-f034-7569-ae14-f7179cc06153` | `01a27fb5-f034-7569-ae14-f7179cc06153` | s3-object-tag |
| primary S3 to S3 mount (MOVE 201) | `archive/journey.txt` | s3 | 12 | `01a27fb5-f034-7569-ae14-f7179cc06153` | `01a27fb5-f034-7569-ae14-f7179cc06153` | s3-object-tag |
| S3 mount to local mount (MOVE 201) | `local/journey.txt` | local | 12 | `01a27fb5-f034-7569-ae14-f7179cc06153` | `(none: not S3)` | nextcloud |
| local mount to S3 mount (MOVE 201) | `archive/journey.txt` | s3 | 12 | `01a27fb5-f034-7569-ae14-f7179cc06153` | `01a27fb5-f034-7569-ae14-f7179cc06153` | s3-object-tag |
| S3 mount to primary S3 (MOVE 201) | `journey.txt` | primary | 12 | `01a27fb5-f034-7569-ae14-f7179cc06153` | `01a27fb5-f034-7569-ae14-f7179cc06153` | s3-object-tag |
| primary S3 to local mount (MOVE 201) | `local/journey.txt` | local | 12 | `01a27fb5-f034-7569-ae14-f7179cc06153` | `(none: not S3)` | nextcloud |
| local mount to primary S3 (MOVE 201) | `journey-final.txt` | primary | 12 | `01a27fb5-f034-7569-ae14-f7179cc06153` | `01a27fb5-f034-7569-ae14-f7179cc06153` | s3-object-tag |

PASS: 3a one record ID through rename, move and six storage changes; the S3 tag follows the object

#### Folder moved across storages
```text
MOVE dossier-d5 -> archive/dossier-d5: HTTP 201
one.txt  file 15 -> 15  record 01a27fb6-2948-76b5-b028-4f50c542140c -> 01a27fb6-2948-76b5-b028-4f50c542140c  tag 01a27fb6-2948-76b5-b028-4f50c542140c
two.txt  file 16 -> 16  record 01a27fb6-2a61-71ce-b5b0-b938a63895da -> 01a27fb6-2a61-71ce-b5b0-b938a63895da  tag 01a27fb6-2a61-71ce-b5b0-b938a63895da
```
PASS: 3b every file in a folder moved across storages keeps its record ID, and the new objects carry it

#### A copy is a new record
COPY journey-final.txt -> journey-copy.txt: HTTP 201, record `01a27fb6-3d88-7044-8bcd-96e86c223039`
PASS: 3c a real copy gets its own record ID

#### Log lines
```text
archiefmeta: record 01a27fb5-f034-7569-ae14-f7179cc06153 assigned to file 12
```
### Criterion 2: the resolver

```text
$ occ archiefmeta:resolver:export
Sent 4 records to the resolver for http://127.0.0.1:8080
```
`GET http://127.0.0.1:8090/r/01a27fb5-f034-7569-ae14-f7179cc06153` -> HTTP 302, Location: http://127.0.0.1:8080/index.php/apps/archiefmeta/r/01a27fb5-f034-7569-ae14-f7179cc06153
`GET http://127.0.0.1:8080/index.php/apps/archiefmeta/r/01a27fb5-f034-7569-ae14-f7179cc06153` (logged in) -> HTTP 303, Location: http://127.0.0.1:8080/index.php/f/12
`GET http://127.0.0.1:8080/index.php/apps/archiefmeta/r/01a27fb5-f034-7569-ae14-f7179cc06153` (not logged in, as a browser) -> HTTP 303, Location: http://127.0.0.1:8080/index.php/login?redirect_url=/index.php/apps/archiefmeta/r/01a27fb5-f034-7569-ae14-f7179cc06153
PASS: 2a resolver -> Nextcloud -> current file (file 12); without login Nextcloud asks to log in

#### The same reference after the file moved to other storage
After MOVE to `archive/journey-final.txt` (file 12): the same reference ends at HTTP 303, Location: http://127.0.0.1:8080/index.php/f/12
PASS: 2b the reference still leads to the file after a storage change

#### Rebuilt from the bucket tags alone
```text
$ php resolver/bin/rebuild-from-bucket.php --endpoint=http://127.0.0.1:9000 --bucket=nc-external --nextcloud=http://127.0.0.1:8080 --clear
01a27fb6-2948-76b5-b028-4f50c542140c  dossier-d5/one.txt
01a27fb6-2a61-71ce-b5b0-b938a63895da  dossier-d5/two.txt
01a27fb5-f034-7569-ae14-f7179cc06153  journey-final.txt
Stored 3 records from bucket nc-external for http://127.0.0.1:8080
```
`GET http://127.0.0.1:8090/r/01a27fb5-f034-7569-ae14-f7179cc06153` -> HTTP 302, Location: http://127.0.0.1:8080/index.php/apps/archiefmeta/r/01a27fb5-f034-7569-ae14-f7179cc06153
`GET http://127.0.0.1:8090/r/00000000-0000-7000-8000-000000000000` (unknown) -> HTTP 404
PASS: 2c an index rebuilt from the bucket alone resolves the record; an unknown record is 404

#### A record no file holds any more
After DELETE (HTTP 204), emptying the trash bin and an export: `GET http://127.0.0.1:8090/r/01a27fb5-f034-7569-ae14-f7179cc06153` -> HTTP 410
PASS: 2d a record whose file is gone answers 410

Resolver health: HTTP 200
### Result: 7 passed, 0 failed
