<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The lookup table from record ID to file, plus the file cache lookups the
 * re-linking needs.
 *
 * @template-extends QBMapper<RecordLink>
 */
class RecordLinkMapper extends QBMapper {
	public const TABLE = 'archiefmeta_record';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, RecordLink::class);
	}

	public function findByRecordId(string $recordId): ?RecordLink {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('record_id', $qb->createNamedParameter($recordId)));
		return $this->findOrNull($qb);
	}

	/**
	 * A page of all records, in ID order.
	 *
	 * @return list<RecordLink>
	 */
	public function findPage(int $offset, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->orderBy('id', 'ASC')
			->setFirstResult($offset)
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findByFileId(int $fileId): ?RecordLink {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		return $this->findOrNull($qb);
	}

	/**
	 * Whether the file cache still has an entry with this file ID.
	 */
	public function fileExists(int $fileId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('fileid')
			->from('filecache')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne();
		$result->closeCursor();
		return $found !== false;
	}

	/**
	 * The storage and internal path of a file as the file cache knows them,
	 * without any jail or share in between.
	 *
	 * @return array{storage: int, path: string}|null
	 */
	public function locationOf(int $fileId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('storage', 'path')
			->from('filecache')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return is_array($row) ? ['storage' => (int)$row['storage'], 'path' => (string)$row['path']] : null;
	}

	/**
	 * The file ID now at a path of a storage, or null when there is none.
	 */
	public function fileIdAt(int $storageId, string $path): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('fileid')
			->from('filecache')
			->where($qb->expr()->eq('storage', $qb->createNamedParameter($storageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('path_hash', $qb->createNamedParameter(md5($path))))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne();
		$result->closeCursor();
		return $found === false ? null : (int)$found;
	}

	private function findOrNull(IQueryBuilder $qb): ?RecordLink {
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
