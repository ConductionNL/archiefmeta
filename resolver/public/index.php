<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Front controller. Configuration comes from the environment:
//   RESOLVER_DB          PDO DSN of the index, default sqlite:<this dir>/../data/index.sqlite
//   RESOLVER_TOKEN       bearer token a Nextcloud uses to feed the index
//   RESOLVER_NEXTCLOUDS  optional, comma-separated base URLs allowed to feed it

require __DIR__ . '/../src/autoload.php';

use RecordResolver\App;
use RecordResolver\Index;

$dsn = getenv('RESOLVER_DB') ?: 'sqlite:' . dirname(__DIR__) . '/data/index.sqlite';
if (str_starts_with($dsn, 'sqlite:') && !is_dir(dirname(substr($dsn, 7)))) {
	mkdir(dirname(substr($dsn, 7)), 0770, true);
}
$allowed = array_values(array_filter(array_map(static fn (string $url): string => rtrim(trim($url), '/'), explode(',', (string)getenv('RESOLVER_NEXTCLOUDS')))));
$app = new App(new Index($dsn), (string)getenv('RESOLVER_TOKEN'), $allowed);

$headers = [];
foreach ($_SERVER as $name => $value) {
	if (str_starts_with((string)$name, 'HTTP_')) {
		$headers[strtolower(str_replace('_', '-', substr((string)$name, 5)))] = (string)$value;
	}
}
[$status, $responseHeaders, $body] = $app->handle((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string)($_SERVER['REQUEST_URI'] ?? '/'), $headers, (string)file_get_contents('php://input'));
http_response_code($status);
foreach ($responseHeaders as $name => $value) {
	header($name . ': ' . $value);
}
echo $body;
