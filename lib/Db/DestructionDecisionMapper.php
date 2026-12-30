<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<DestructionDecision>
 */
class DestructionDecisionMapper extends QBMapper {
	public const TABLE = 'archiefmeta_destruction';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, DestructionDecision::class);
	}

	public function findByReference(string $reference): ?DestructionDecision {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('reference', $qb->createNamedParameter($reference)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return list<DestructionDecision> */
	public function findAllDecisions(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE)->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
}
