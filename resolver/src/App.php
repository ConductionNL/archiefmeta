<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace RecordResolver;

use JsonException;

/**
 * The HTTP surface of the resolver.
 *
 *   GET  /r/<record-id>  302 to <nextcloud>/index.php/apps/archiefmeta/r/<record-id>,
 *                        404 for an unknown record, 410 for a record no file holds any more
 *   POST /api/records    feed from a Nextcloud (bearer token):
 *                        {"nextcloud": "https://cloud.example", "records": [{"recordId": "...", "state": "linked"}]}
 *   GET  /health         200
 *
 * The resolver only redirects. It never serves content and knows no paths; access
 * control stays in Nextcloud, which answers the redirect.
 */
final class App {
	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
	private const MAX_RECORDS = 5000;

	/**
	 * @param list<string> $allowedNextclouds base URLs a feed may name; empty allows any
	 */
	public function __construct(
		private Index $index,
		private string $token,
		private array $allowedNextclouds = [],
	) {
	}

	/**
	 * @param array<string, string> $headers lower-case names
	 * @return array{0: int, 1: array<string, string>, 2: string}
	 */
	public function handle(string $method, string $path, array $headers = [], string $body = '', ?int $now = null): array {
		$path = '/' . trim((string)parse_url($path, PHP_URL_PATH), '/');
		if ($method === 'GET' && $path === '/health') {
			return self::json(200, ['status' => 'ok', 'records' => $this->index->count()]);
		}
		if ($method === 'GET' && preg_match('#^/r/([^/]+)$#', $path, $match) === 1) {
			return $this->resolve(strtolower(rawurldecode($match[1])));
		}
		if ($path === '/api/records') {
			return $method === 'POST' ? $this->feed($headers, $body, $now ?? time()) : self::json(405, ['error' => 'method not allowed']);
		}
		return self::json(404, ['error' => 'not found']);
	}

	/**
	 * @return array{0: int, 1: array<string, string>, 2: string}
	 */
	private function resolve(string $recordId): array {
		if (preg_match(self::UUID, $recordId) !== 1) {
			return self::json(404, ['error' => 'not a record ID']);
		}
		$record = $this->index->find($recordId);
		if ($record === null) {
			return self::json(404, ['error' => 'unknown record']);
		}
		if ($record['state'] !== 'linked') {
			return self::json(410, ['error' => 'no file holds this record any more', 'state' => $record['state']]);
		}
		$location = rtrim($record['nextcloud'], '/') . '/index.php/apps/archiefmeta/r/' . $recordId;
		return [302, ['Location' => $location, 'Cache-Control' => 'no-store', 'Content-Type' => 'text/plain; charset=utf-8'], $location . "\n"];
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{0: int, 1: array<string, string>, 2: string}
	 */
	private function feed(array $headers, string $body, int $now): array {
		$given = (string)($headers['authorization'] ?? '');
		if ($this->token === '' || !hash_equals('Bearer ' . $this->token, $given)) {
			return self::json(401, ['error' => 'a valid bearer token is required']);
		}
		try {
			$data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return self::json(400, ['error' => 'the body is not JSON']);
		}
		$nextcloud = is_array($data) ? rtrim((string)($data['nextcloud'] ?? ''), '/') : '';
		$records = is_array($data) && is_array($data['records'] ?? null) ? $data['records'] : null;
		if (!preg_match('#^https?://[^\s/]+#', $nextcloud) || $records === null || count($records) > self::MAX_RECORDS) {
			return self::json(400, ['error' => 'expected {"nextcloud": "<url>", "records": [...]} with at most ' . self::MAX_RECORDS . ' records']);
		}
		if ($this->allowedNextclouds !== [] && !in_array($nextcloud, $this->allowedNextclouds, true)) {
			return self::json(403, ['error' => 'this Nextcloud may not feed the resolver']);
		}
		$clean = [];
		foreach ($records as $record) {
			$id = strtolower((string)(is_array($record) ? ($record['recordId'] ?? '') : ''));
			$state = (string)(is_array($record) ? ($record['state'] ?? 'linked') : '');
			if (preg_match(self::UUID, $id) !== 1 || preg_match('/^[a-z]{1,16}$/', $state) !== 1) {
				return self::json(400, ['error' => 'invalid record', 'record' => $record]);
			}
			$clean[] = ['recordId' => $id, 'state' => $state];
		}
		return self::json(200, ['stored' => $this->index->store($nextcloud, $clean, 'feed', $now)]);
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array{0: int, 1: array<string, string>, 2: string}
	 */
	private static function json(int $status, array $data): array {
		return [$status, ['Content-Type' => 'application/json'], json_encode($data, JSON_UNESCAPED_SLASHES) . "\n"];
	}
}
