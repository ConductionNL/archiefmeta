<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace RecordResolver;

use PDO;

/**
 * The resolver's only state: record ID => the Nextcloud that holds it, and its state.
 *
 * It holds no paths, names or content. It can be thrown away and rebuilt from the
 * record ID tags in the storage (BucketScanner) or from a Nextcloud export.
 */
final class Index {
	private PDO $db;

	public function __construct(string $dsn) {
		$this->db = new PDO($dsn);
		$this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->db->exec('CREATE TABLE IF NOT EXISTS records (
			record_id TEXT PRIMARY KEY,
			nextcloud TEXT NOT NULL,
			state TEXT NOT NULL,
			source TEXT NOT NULL,
			updated_at INTEGER NOT NULL
		)');
	}

	/**
	 * @param list<array{recordId: string, state: string}> $records
	 * @return int the number of records stored
	 */
	public function store(string $nextcloud, array $records, string $source, int $now): int {
		$statement = $this->db->prepare('INSERT INTO records (record_id, nextcloud, state, source, updated_at) VALUES (:id, :nc, :state, :source, :now)
			ON CONFLICT(record_id) DO UPDATE SET nextcloud = excluded.nextcloud, state = excluded.state, source = excluded.source, updated_at = excluded.updated_at');
		$count = 0;
		$this->db->beginTransaction();
		foreach ($records as $record) {
			$statement->execute([':id' => $record['recordId'], ':nc' => $nextcloud, ':state' => $record['state'], ':source' => $source, ':now' => $now]);
			$count++;
		}
		$this->db->commit();
		return $count;
	}

	/**
	 * @return array{nextcloud: string, state: string, source: string, updated_at: int}|null
	 */
	public function find(string $recordId): ?array {
		$statement = $this->db->prepare('SELECT nextcloud, state, source, updated_at FROM records WHERE record_id = :id');
		$statement->execute([':id' => $recordId]);
		$row = $statement->fetch(PDO::FETCH_ASSOC);
		if (!is_array($row)) {
			return null;
		}
		return ['nextcloud' => (string)$row['nextcloud'], 'state' => (string)$row['state'], 'source' => (string)$row['source'], 'updated_at' => (int)$row['updated_at']];
	}

	public function count(): int {
		return (int)$this->db->query('SELECT COUNT(*) FROM records')->fetchColumn();
	}

	public function clear(): void {
		$this->db->exec('DELETE FROM records');
	}
}
