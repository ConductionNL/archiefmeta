---
title: Record ID live run
sidebar_position: 4
description: Live run of the durable record ID on Nextcloud 34 with MinIO, 23 of 23 checks passed, including scenario G.
---

<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

Evidence for [Durable record ID](../record-id.md). Run on 30 November 2026 with `tests/Integration/record-id-live.sh` against Nextcloud 34.0.0 with MinIO (the vng-ol test environment of [S3 Object Lock deletes](./s3-object-lock-deletes.md)), as the regular user `recordtest`. `ext-external` is a versioned bucket with Object Lock; `ext-partial` is the bucket of Setup G, whose policy denies `s3:DeleteObject` under `folderG/`. The trash bin app was enabled. Outputs are as printed.

The `occ archiefmeta:show` table lists the stored values. It still has the file ID fallback for identificatie next to the record ID; the API and the sidebar drop that fallback when a record ID exists. `occ archiefmeta:resolve` prints the path as the first user whose mount it finds (here `admin`), because the external mounts are available to all users.


## a. Record ID on upload, carried as an S3 tag
- PASS: upload to ext-external (HTTP 201)
- fileid 418, record ID 01a22bd5-4a14-7c17-9d72-cd068528a082
```text
$ occ archiefmeta:show 418
+---------------+--------------------------------------+-----------------------+---------------------------+--------------------------------------------------------+
| Field         | Value(s)                             | Source                | Read at                   | Details                                                |
+---------------+--------------------------------------+-----------------------+---------------------------+--------------------------------------------------------+
| bewaartermijn | 2026-12-01T09:42:07+00:00            | s3-object-lock        | 2026-11-30T09:42:08+00:00 | legalHold=OFF                                          |
|               |                                      |                       |                           | mode=GOVERNANCE                                        |
| identificatie | 418                                  | nextcloud-fileid      | 2026-11-30T09:42:08+00:00 | instanceId=ocjvte0eczwv                                |
| identificatie | 01a22bd5-4a14-7c17-9d72-cd068528a082 | archiefmeta-record-id | 2026-11-30T09:42:08+00:00 | identificatieBron=Nextcloud archiefmeta (ocjvte0eczwv) |
|               |                                      |                       |                           | carrier=s3-object-tag                                  |
|               |                                      |                       |                           | tagState=ok                                            |
+---------------+--------------------------------------+-----------------------+---------------------------+--------------------------------------------------------+
```
```text
$ mc tag list s3/vng-ol-external/d5-1796031720/besluit.txt
Name                  : http://127.0.0.1:9000/vng-ol-external/d5-1796031720/besluit.txt
archiefmeta-record-id : 01a22bd5-4a14-7c17-9d72-cd068528a082
```
- PASS: record ID assigned on upload
- PASS: S3 tag carries the record ID

## b. Same ID after rename, move and a new upload
- rename -> HTTP 201
- PASS: rename keeps the record ID (fileid 418)
- PASS: renamed object carries the tag
- move -> HTTP 201
- PASS: move keeps the record ID (fileid 418)
- new upload -> HTTP 204
- PASS: new upload keeps the record ID (fileid 418)
```text
$ mc ls --versions s3/vng-ol-external/d5-1796031720/archief/besluit-hernoemd.txt
[2026-11-30 09:42:28 UTC]    29B STANDARD 99a68fbb-c21b-4a0d-8268-389b502d1cd4 v2 PUT besluit-hernoemd.txt
[2026-11-30 09:42:24 UTC]    29B STANDARD bd0fc8c0-0288-4cda-b5c1-641251a275d0 v1 PUT besluit-hernoemd.txt
```
```text
$ mc tag list --version-id 99a68fbb-c21b-4a0d-8268-389b502d1cd4 s3/vng-ol-external/d5-1796031720/archief/besluit-hernoemd.txt
Name                  : http://127.0.0.1:9000/vng-ol-external/d5-1796031720/archief/besluit-hernoemd.txt (99a68fbb-c21b-4a0d-8268-389b502d1cd4)
archiefmeta-record-id : 01a22bd5-4a14-7c17-9d72-cd068528a082
```
- PASS: the new S3 version (99a68fbb-c21b-4a0d-8268-389b502d1cd4) carries the tag

## c. A copy gets a different ID
- copy -> HTTP 201
```text
$ occ archiefmeta:show 423
+---------------+--------------------------------------+-----------------------+---------------------------+--------------------------------------------------------+
| Field         | Value(s)                             | Source                | Read at                   | Details                                                |
+---------------+--------------------------------------+-----------------------+---------------------------+--------------------------------------------------------+
| bewaartermijn | 2026-12-01T09:42:34+00:00            | s3-object-lock        | 2026-11-30T09:42:35+00:00 | legalHold=OFF                                          |
|               |                                      |                       |                           | mode=GOVERNANCE                                        |
| identificatie | 423                                  | nextcloud-fileid      | 2026-11-30T09:42:35+00:00 | instanceId=ocjvte0eczwv                                |
| identificatie | 01a22bd5-b244-78d8-b581-2407b861f0dc | archiefmeta-record-id | 2026-11-30T09:42:35+00:00 | identificatieBron=Nextcloud archiefmeta (ocjvte0eczwv) |
|               |                                      |                       |                           | carrier=s3-object-tag                                  |
|               |                                      |                       |                           | tagState=ok                                            |
|               |                                      |                       |                           | copiedFrom=01a22bd5-4a14-7c17-9d72-cd068528a082        |
+---------------+--------------------------------------+-----------------------+---------------------------+--------------------------------------------------------+
```
- PASS: copy (fileid 423) has its own record ID 01a22bd5-b244-78d8-b581-2407b861f0dc
- PASS: copy's S3 tag is overwritten with its own ID
- PASS: original keeps its ID

## d. Scenario G: refused folder delete gives new file IDs, the records follow
- g1.txt: fileid 426, record 01a22bd5-f126-7d3f-b9b0-6b09ae804214, S3 tag 01a22bd5-f126-7d3f-b9b0-6b09ae804214
- g2.txt: fileid 427, record 01a22bd6-1334-77d8-aec9-376a96785051, S3 tag 01a22bd6-1334-77d8-aec9-376a96785051
- g3.txt: fileid 428, record 01a22bd6-2dfa-7ff7-ad9b-2d6baa45ad9b, S3 tag 01a22bd6-2dfa-7ff7-ad9b-2d6baa45ad9b
- DELETE ext-partial/folderG -> HTTP 204
```text
$ mc ls --recursive s3/vng-ol-partial/folderG/d5-1796031720/
[2026-11-30 09:42:44 UTC]     0B STANDARD /
[2026-11-30 09:42:49 UTC]    15B STANDARD g1.txt
[2026-11-30 09:42:58 UTC]    15B STANDARD g2.txt
[2026-11-30 09:43:05 UTC]    15B STANDARD g3.txt
```
- PASS: g1.txt: the new file ID 431 already carries the record, before any resolve
```text
$ occ archiefmeta:resolve 01a22bd5-f126-7d3f-b9b0-6b09ae804214
recordId:     01a22bd5-f126-7d3f-b9b0-6b09ae804214
state:        linked
fileId:       431
path:         /admin/files/ext-partial/folderG/d5-1796031720/g1.txt
storageId:    6
internalPath: folderG/d5-1796031720/g1.txt
carrier:      s3-object-tag
tagState:     ok
copiedFrom:   -
relinkedFrom: 426
relinkedAt:   2026-11-30T09:43:16+00:00
```
- PASS: g1.txt: file ID changed (426 -> 431)
- PASS: g1.txt: resolve finds the record under the new file ID 431
- PASS: g2.txt: the new file ID 432 already carries the record, before any resolve
```text
$ occ archiefmeta:resolve 01a22bd6-1334-77d8-aec9-376a96785051
recordId:     01a22bd6-1334-77d8-aec9-376a96785051
state:        linked
fileId:       432
path:         /admin/files/ext-partial/folderG/d5-1796031720/g2.txt
storageId:    6
internalPath: folderG/d5-1796031720/g2.txt
carrier:      s3-object-tag
tagState:     ok
copiedFrom:   -
relinkedFrom: 427
relinkedAt:   2026-11-30T09:43:16+00:00
```
- PASS: g2.txt: file ID changed (427 -> 432)
- PASS: g2.txt: resolve finds the record under the new file ID 432
- PASS: g3.txt: the new file ID 433 already carries the record, before any resolve
```text
$ occ archiefmeta:resolve 01a22bd6-2dfa-7ff7-ad9b-2d6baa45ad9b
recordId:     01a22bd6-2dfa-7ff7-ad9b-2d6baa45ad9b
state:        linked
fileId:       433
path:         /admin/files/ext-partial/folderG/d5-1796031720/g3.txt
storageId:    6
internalPath: folderG/d5-1796031720/g3.txt
carrier:      s3-object-tag
tagState:     ok
copiedFrom:   -
relinkedFrom: 428
relinkedAt:   2026-11-30T09:43:16+00:00
```
- PASS: g3.txt: file ID changed (428 -> 433)
- PASS: g3.txt: resolve finds the record under the new file ID 433

## e. OCS resolve respects access
```text
$ GET records/01a22bd6-8660-7b69-9c54-ea28fce91ac5 as recordtest
{"ocs":{"meta":{"status":"ok","statuscode":200,"message":"OK"},"data":{"recordId":"01a22bd6-8660-7b69-9c54-ea28fce91ac5","fileId":440,"path":"\/d5-1796031720-eigen.txt","name":"d5-1796031720-eigen.txt"}}} HTTP 200
$ GET records/01a22bd6-8660-7b69-9c54-ea28fce91ac5 as recordother
{"ocs":{"meta":{"status":"failure","statuscode":404,"message":""},"data":{"message":"Record not found"}}} HTTP 404
$ GET records/01a22bd5-4a14-7c17-9d72-cd068528a082 as recordtest
{"ocs":{"meta":{"status":"ok","statuscode":200,"message":"OK"},"data":{"recordId":"01a22bd5-4a14-7c17-9d72-cd068528a082","fileId":418,"path":"\/ext-external\/d5-1796031720\/archief\/besluit-hernoemd.txt","name":"besluit-hernoemd.txt"}}} HTTP 200
```
- PASS: owner resolves a private file (fileid 440)
- PASS: another user gets 404 for the same record
- PASS: owner resolves the renamed, moved and rewritten file to fileid 418

- Result: 23 passed, 0 failed
- Tags set for http://127.0.0.1:9000/vng-ol-external/d5-1796031720/archief/besluit-hernoemd.txt.
- Name                       : http://127.0.0.1:9000/vng-ol-external/d5-1796031720/archief/besluit-hernoemd.txt
- archiefmeta-record-id      : 01a22bd5-4a14-7c17-9d72-cd068528a082
- mdto-classificatie         : Openbaar
- mdto-identificatie         : ZD-2026-0142
- mdto-identificatie-systeem : Zaaksysteem
- 418 /admin/files/ext-external/d5-1796031720/archief/besluit-hernoemd.txt: 3 field(s) from s3-object-tags, s3-object-lock; record ID 01a22bd5-4a14-7c17-9d72-cd068528a082 (s3-object-tag, tag ok)
- Refreshed 1 file(s).
