#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
// Rebuilds the index from the record ID tags in a bucket, without Nextcloud.
//
//   AWS_ACCESS_KEY_ID=... AWS_SECRET_ACCESS_KEY=... php bin/rebuild-from-bucket.php \
//     --endpoint=https://s3.example --region=us-east-1 --bucket=archive --nextcloud=https://cloud.example [--clear]
//
// Every object tagged archiefmeta-record-id is stored as held by the given Nextcloud.

require __DIR__ . '/../src/autoload.php';

use RecordResolver\BucketScanner;
use RecordResolver\Index;

$options = getopt('', ['endpoint:', 'region::', 'bucket:', 'nextcloud:', 'db::', 'clear']);
foreach (['endpoint', 'bucket', 'nextcloud'] as $required) {
	if (!isset($options[$required]) || !is_string($options[$required])) {
		fwrite(STDERR, "Usage: rebuild-from-bucket.php --endpoint=<url> --bucket=<name> --nextcloud=<url> [--region=us-east-1] [--db=<dsn>] [--clear]\n");
		exit(2);
	}
}
$dsn = is_string($options['db'] ?? null) ? $options['db'] : (getenv('RESOLVER_DB') ?: 'sqlite:' . dirname(__DIR__) . '/data/index.sqlite');
$index = new Index($dsn);
if (isset($options['clear'])) {
	$index->clear();
}
$scanner = new BucketScanner((string)$options['endpoint'], is_string($options['region'] ?? null) ? $options['region'] : 'us-east-1', (string)getenv('AWS_ACCESS_KEY_ID'), (string)getenv('AWS_SECRET_ACCESS_KEY'));
$found = $scanner->scan((string)$options['bucket']);
$records = array_map(static fn (string $id): array => ['recordId' => $id, 'state' => 'linked'], array_keys($found));
$stored = $index->store(rtrim((string)$options['nextcloud'], '/'), $records, 'bucket:' . $options['bucket'], time());
foreach ($found as $id => $key) {
	echo $id . '  ' . $key . "\n";
}
echo 'Stored ' . $stored . ' records from bucket ' . $options['bucket'] . ' for ' . $options['nextcloud'] . "\n";
