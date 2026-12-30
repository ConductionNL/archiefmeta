<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Changelog

All notable changes to this app are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## 0.3.0 - unreleased

### Added

- Storage lock (off by default, `storage_lock_enabled`): on S3 primary object storage and S3 external storage, a delete of a file or folder, a move into the trash bin and a rename on an external mount are refused with HTTP 403 and the reason when the storage holds an Object Lock retention date in the future or a legal hold on the object.
- Destruction decisions: `occ archiefmeta:destruction:register`, `:list` and `:execute`. Carrying out a decision deletes every version of the covered records with a separate storage account that may bypass GOVERNANCE retention, and refuses COMPLIANCE mode and legal hold.
- Every refusal, decision and destruction is logged with the record ID, and sent to the audit log.
- The app now loads as a filesystem app, so the storage wrapper is in place before the filesystem is set up.
- Moves across storages keep the record ID: files that changed storage are tagged again on the new object, and the record follows a file whose move gave it a new file ID, also for every file in a moved folder.
- A durable reference from outside Nextcloud: `/apps/archiefmeta/r/<record-id>` redirects to the current file, and the standalone resolver in `resolver/` redirects `/r/<record-id>` to the Nextcloud that holds the record. The app feeds it every 15 minutes or with `occ archiefmeta:resolver:export`; it can also rebuild its index from the bucket tags alone.
- Log lines about a record (assigned, moved, resolved) carry the record ID.

## 0.2.0 - unreleased

### Added

- Durable record ID: every file gets a UUID version 7 that survives renames, moves and new versions. It is kept in a lookup table, stored as read-only file metadata and, on S3, carried with the object as the tag `archiefmeta-record-id`.
- Re-linking: when the same S3 object shows up under a new file ID, as after a refused folder delete or a rescan, the record follows it. A copy gets a new ID.
- Command `archiefmeta:resolve` and read-only OCS endpoint `GET /api/v1/records/{recordId}`.
- The Archive tab shows the record ID as a second identificatie with its own bron. It replaces the file ID fallback.

## 0.1.0 - 2026-11-16

### Added

- Read-only "Archive" tab in the Files sidebar with classificatie, bewaartermijn, zorgdrager and identificatie, each with source and read time.
- S3 source: Object Lock retention and legal hold, user metadata and tags (`mdto-*`), for primary object storage and external S3 mounts.
- Administrator source through `occ archiefmeta:set`, and a Nextcloud file ID fallback for identificatie.
- Storage as core file metadata with `EDIT_FORBIDDEN`, behind `IMetadataStore` for the planned schema API switch.
- Commands `archiefmeta:refresh`, `archiefmeta:show` and `archiefmeta:set`.
- Read-only OCS endpoint `GET /api/v1/files/{fileId}`.
- English and Dutch translations.
