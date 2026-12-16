<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Record resolver

A small, standalone resolver for durable record references. A reference such as

```
https://resolver.example.org/r/01a27f81-c450-7538-98e1-238f6111a58a
```

stays valid when the file moves, is renamed, moves to other storage, or the record moves to another Nextcloud. The resolver redirects to the Nextcloud that holds the record, and that Nextcloud redirects to the file. The resolver never serves content and knows no paths or names. Access control stays in Nextcloud.

It is part of the [Archive metadata](../README.md) app repository but depends on nothing in it: plain PHP 8.2 with PDO SQLite and curl, no Composer packages. Another organisation can copy this directory and run it.

## How it works

```
client -> GET /r/<record-id>  (resolver)
       <- 302 <nextcloud>/index.php/apps/archiefmeta/r/<record-id>
client -> GET /index.php/apps/archiefmeta/r/<record-id>  (Nextcloud, login and sharing rules apply)
       <- 303 /index.php/f/<current file id>
```

The resolver holds one index: record ID, the Nextcloud that holds it, and its state. It has two feeds.

1. **From Nextcloud.** The archiefmeta app sends every record ID with its state (`linked`, `missing`) to `POST /api/records`: every 15 minutes as a background job, or with `occ archiefmeta:resolver:export`.
2. **From the storage alone.** `bin/rebuild-from-bucket.php` lists a bucket and reads each object's `archiefmeta-record-id` tag. This is what travels with the object, so the index can be rebuilt without Nextcloud, for example after losing the resolver's database.

## Answers

| Request | Answer |
|---|---|
| `GET /r/<record-id>`, record held by a file | 302 to the Nextcloud's `/index.php/apps/archiefmeta/r/<record-id>` |
| `GET /r/<record-id>`, no file holds it any more | 410 |
| `GET /r/<record-id>`, unknown or malformed | 404 |
| `POST /api/records` without the bearer token | 401 |
| `GET /health` | 200 with the number of records |

## Run it

```bash
RESOLVER_TOKEN=<long random token> \
RESOLVER_NEXTCLOUDS=https://cloud.example.org \
RESOLVER_DB=sqlite:/var/lib/resolver/index.sqlite \
php -S 0.0.0.0:8090 -t public
```

Any PHP-capable web server works: point the document root at `public/` and route every request to `public/index.php`. `RESOLVER_NEXTCLOUDS` is optional; when set, only those Nextclouds may feed the index.

On the Nextcloud side:

```bash
occ config:app:set archiefmeta resolver_url --value=https://resolver.example.org
occ config:app:set archiefmeta resolver_token --value=<the same token> --sensitive
occ config:app:set archiefmeta resolver_nextcloud_url --value=https://cloud.example.org   # optional
occ archiefmeta:resolver:export
```

Rebuild from a bucket:

```bash
AWS_ACCESS_KEY_ID=<key> AWS_SECRET_ACCESS_KEY=<secret> php bin/rebuild-from-bucket.php \
  --endpoint=https://s3.example.org --region=us-east-1 --bucket=archive \
  --nextcloud=https://cloud.example.org [--clear]
```

The account only needs `s3:ListBucket` and `s3:GetObjectTagging`.

## What it does not do

- On storage that is not S3 the record ID lives only in Nextcloud. Such records reach the resolver through the Nextcloud feed, not through a bucket rebuild.
- The resolver does not check that a user may see a file. Nextcloud does that when it answers the redirect, and answers 404 when the user may not.

## Tests

```bash
php tests/run.php
```

## Licence

AGPL-3.0-or-later, like the rest of this repository.
