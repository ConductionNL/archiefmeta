---
sidebar_position: 4
description: How archiefmeta gives every file a durable record ID that survives renames, moves, new versions and a new Nextcloud file ID, and how to resolve it.
---

<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Durable record ID

Nextcloud identifies a file by its `fileid`, a number the instance counts up. The number survives a rename and a move, but not everything. When an S3 storage refuses a folder delete, Nextcloud forgets the files and finds them again under new file IDs, in the same request (scenario G in [S3 Object Lock deletes](./evidence/s3-object-lock-deletes.md)). Shares, tags and links on the old IDs are lost.

A hash does not fill the gap either. A hash identifies one version of the content and changes with every new version. An archive needs one ID per record that:

- stays the same across renames, moves and new versions;
- travels with the object in the storage;
- resolves to the file that holds the record now.

A copy is a new record and gets a new ID.

This is the proof of concept for deliverable D5 and for the narrowed form of [nextcloud/server#66499](https://github.com/nextcloud/server/issues/66499): Nextcloud does not have to create the ID, only carry it.

## The ID

A record ID is a UUID version 7 (RFC 9562), for example `019ad3f2-6a1b-7c3d-8e4f-0123456789ab`.

- It needs no central counter, so two instances never issue the same ID.
- The first 48 bits are the time of issue in milliseconds. IDs sort by age, which keeps the index of the lookup table compact. The time is the moment the record was first seen, which is not confidential.
- Version 4 would also work. It carries no time and is equally unique, but scatters inserts over the index.

In MDTO terms the record ID is an `identificatie` with its own `identificatieBron`. MDTO allows more than one `identificatie`, so the organisation's own kenmerk from the storage stays next to it. The bron defaults to `Nextcloud archiefmeta (<instance id>)`. An administrator sets a readable one:

```bash
occ config:app:set archiefmeta record_id_bron --value "Gemeente Voorbeeld, Nextcloud"
```

## Where it lives

| Place | What | Travels with the object |
|---|---|---|
| Lookup table `archiefmeta_record` | Record ID, current file ID, last known storage and path, carrier, tag state, copy and re-link history | No. The authority inside Nextcloud. |
| S3 object tag `archiefmeta-record-id` | The record ID on the current object version | Yes |
| File metadata `archiefmeta-record-id` | The record ID with its source, `EDIT_FORBIDDEN` like every other field | No. Read-only for clients. |

### Why a tag and not object metadata

On a versioned bucket both object metadata (`x-amz-meta-*`) and tags belong to one version. Object metadata can only change by rewriting the object, which creates a new version and, under Object Lock, a new retention date. The record ID is added after Nextcloud writes the object, so it has to be a tag: `PutObjectTagging` changes the tags of an existing version in place.

An object has at most ten tags. The MDTO fields use up to eight, the record ID needs one. `PutObjectTagging` replaces the whole tag set, so the app reads the other tags first and writes them back unchanged. When an object already has ten other tags, the record ID cannot be added: the tag state becomes `failed` and the ID stays in Nextcloud.

### Storage that is not S3

On local disk, SMB or any storage the app cannot tag, the ID lives only in the lookup table and the file metadata. The sidebar says so: "Kept in Nextcloud only. This storage cannot carry it with the object." Such an ID survives a rename, a move and a new version, because those keep the file ID, but not an event that gives the file a new file ID.

## How it is assigned

The listener that already re-reads archival metadata after a file is written, copied or moved first makes sure the file has a record ID. In order:

1. Look up the file ID in the lookup table. A file that has an ID keeps it, whatever its object tag says.
2. Otherwise read the tag of the object.
   - No tag: issue a new ID.
   - A tag with the ID of a file that still exists, or the event is a copy: this is a copy. Issue a new ID and note which record it was copied from.
   - A tag with the ID of a file that no longer exists: the same object came back under a new file ID. Re-link the record to it.
   - A tag with an ID the instance never saw, for example after a restore into a new instance: adopt it.
3. Write the lookup table.
4. Put the tag on the current object version, unless it already carries this ID.
5. Store the ID as file metadata.

### Write order and races

Nextcloud writes the object first and fires the write event afterwards. A new version has no tags, so for a moment the current version carries no record ID. The app tags it right after the write. It cannot tag during the upload: S3 can take tags with the upload request (`x-amz-tagging`), but Nextcloud core sends that request and offers no hook for it. That is the core change this proof of concept asks for.

The lookup table is written before the tag. If S3 refuses or is down, the ID is not lost: it stays in the table and the metadata, the tag state becomes `failed`, and the next write, move or `occ archiefmeta:refresh` writes the tag again. If the table write fails, nothing is tagged and the next event starts over.

To tag the version the app saw, it asks `HeadObject` for the current version ID and reads and writes the tags of that version. When two uploads follow each other quickly, each write event tags its own version. A version written outside Nextcloud gets the tag at the next refresh.

Two requests that handle the same new file at once both try to insert a row. The unique index on the file ID lets one win; the other reads the winning row and tags with that ID.

## How it is re-linked

When the same object shows up under a new file ID, the record follows it. Two file cache listeners handle this, so it does not matter in which order core removes the old entry and adds the new one:

- **Entry added** (`CacheEntryInsertedEvent`). On an external S3 mount the app reads the tag of the object. If it carries the ID of a file that no longer exists, the record moves to the new file ID. If that file still exists, it is a copy and the write or copy event gives it a new ID.
- **Entry removed** (`CacheEntryRemovedEvent`). If the record's file ID disappears and the same path already has a new file ID whose object carries the record ID, the record moves there. Otherwise the record is marked `missing`.

Primary object storage is skipped by the first listener. Its object key is `urn:oid:<fileid>`, so a new file ID always means a new object.

Resolving a record checks once more: if the stored file ID is gone, the app looks at the file now at the last known storage and path, and re-links when its object carries the record ID.

The lookup table keeps `relinked_from` and `relinked_at`, and the sidebar shows "Found again after the file ID changed (was 426)".

![A file of scenario G after the refused folder delete: new file ID, same record ID](./screenshots/archiefmeta-record-id-scenario-g-en.png)

The [live run](./evidence/record-id-live.md) shows every step with real outputs: upload, rename, move, new version, copy, scenario G and access control on resolve.

### Moves across storages

Nextcloud moves a file to another storage by copying the bytes and deleting the source: primary object storage to an external S3 mount, an S3 mount to a local mount, and back. On Nextcloud 34 and 35 a WebDAV move keeps the file ID, but the new object does not carry the tags of the old one. The app remembers the file IDs and mount points under the moved file or folder just before the move (`BeforeNodeRenamedEvent`). After the move (`NodeRenamedEvent`) every file that changed storage is tagged again, and when a move did give a file a new file ID, the record follows it there. For a folder, every file in it keeps its record.

A copy is still a new record. On storage that is not S3 the ID lives only in Nextcloud.

The [D5 acceptance run](./evidence/d5-acceptance.md) shows one record through a rename, a move and six storage changes.

Only the record ID is re-linked. Shares, system tags and comments on the old file ID stay lost; that is core's part. The other archival fields of the new file ID are read again on the next write or `occ archiefmeta:refresh`.

## How it resolves

```bash
occ archiefmeta:resolve 019ad3f2-6a1b-7c3d-8e4f-0123456789ab
occ archiefmeta:resolve 019ad3f2-6a1b-7c3d-8e4f-0123456789ab --json
```

The command prints the current file ID and path, the carrier and tag state, and where the record came from. It exits with 1 when the record is unknown or `missing`.

Over OCS, for any logged-in user:

```text
GET /ocs/v2.php/apps/archiefmeta/api/v1/records/{recordId}
```

```json
{"recordId": "019ad3f2-…", "fileId": 111, "path": "/ext-partial/folderG/g1.txt", "name": "g1.txt"}
```

The endpoint looks the record up and then searches the file in the caller's own folder. It answers only for files the caller can open, with the path as the caller sees it. An unknown record, a missing record and a record in a file the caller cannot open all give the same 404, so the endpoint does not reveal which record IDs exist. There is no write endpoint.

Resolving may repair the lookup table (re-link or mark missing) before the access check. That writes nothing the caller can see.

### A durable reference from outside Nextcloud

A link such as `https://resolver.example.org/r/<record-id>` stays valid whatever happens to the file. Two hops:

1. The standalone [resolver](https://github.com/ConductionNL/archiefmeta/tree/development/resolver) redirects to the Nextcloud that holds the record: `<nextcloud>/index.php/apps/archiefmeta/r/<record-id>`.
2. That Nextcloud route redirects to the file that holds the record now (`/index.php/f/<fileid>`). It asks the user to log in and answers 404 for a file the user cannot open, like the OCS endpoint.

The resolver keeps only record IDs, the Nextcloud that holds each one and its state. The app feeds it every 15 minutes, or with `occ archiefmeta:resolver:export`, once the admin sets `resolver_url` and `resolver_token`. It can also rebuild its index from the `archiefmeta-record-id` tags in a bucket, without Nextcloud. A record no file holds any more answers 410.

## In the sidebar

![The Archive tab with the organisation's kenmerk from the storage and the record ID with its own bron](./screenshots/archiefmeta-record-id-kenmerk-en.png)

The Archive tab shows the record ID as an extra identificatie, labelled "Record ID", with its source, its bron and whether it travels with the object. When the storage has a kenmerk, both are shown. The former fallback, the Nextcloud file ID with the warning that it is not durable, is shown only for files without a record ID.

`GET /ocs/v2.php/apps/archiefmeta/api/v1/files/{fileId}` returns it as an item with `"key": "identificatie-record-id"` and `"field": "identificatie"`.

## Existing files

Files that existed before the app was updated get a record ID at their next write, move or copy, or with:

```bash
occ archiefmeta:refresh alice/files --recursive
```

## Limits

- **Proof of concept.** The record ID is issued and carried by an app. Nextcloud core does not know it.
- **Tags lag the upload.** Between the upload and the tag write the current version carries no record ID. A crash in that window leaves a version without tag. The lookup table still has the ID and writes the tag at the next event or refresh.
- **Older versions.** Versions written before the app tagged them carry no tag. Only the current version is guaranteed to carry it.
- **Ten tags.** An object that already has ten other tags cannot carry the record ID.
- **Cost of the cache listener.** Every new file cache entry on an external S3 mount costs one `GetObjectTagging` request, also during a scan of a large bucket.
- **Copies outside Nextcloud.** A copy made directly in S3 carries the tag of the original. Nextcloud sees it as a new file; because the original still exists, the app treats it as a copy and gives it a new ID at the first write or refresh. Until then it shows no record ID.
- **Non-S3 storage.** The ID does not travel with the object there, see above. A rebuild of the resolver from a bucket finds only records on S3.
- **Re-linking needs the same object.** It works when the object is untouched, as in a refused delete or a rescan. A restore that writes a new object without its tags, or a move outside Nextcloud to another key, is found only when the tag came along.
