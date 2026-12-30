<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Db;

use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * A registered destruction decision: a reference, the date it was taken, who took
 * it, and the record IDs it covers. Carrying it out never touches more than these.
 *
 * @method string getReference()
 * @method void setReference(string $reference)
 * @method string getDecidedOn()
 * @method void setDecidedOn(string $decidedOn)
 * @method string getDecidedBy()
 * @method void setDecidedBy(string $decidedBy)
 * @method string getRecordIds()
 * @method void setRecordIds(string $recordIds)
 * @method string getRegisteredBy()
 * @method void setRegisteredBy(string $registeredBy)
 * @method int getRegisteredAt()
 * @method void setRegisteredAt(int $registeredAt)
 * @method int|null getExecutedAt()
 * @method void setExecutedAt(?int $executedAt)
 * @method string|null getResult()
 * @method void setResult(?string $result)
 */
class DestructionDecision extends Entity {
	protected string $reference = '';
	protected string $decidedOn = '';
	protected string $decidedBy = '';
	protected string $recordIds = '[]';
	protected string $registeredBy = '';
	protected int $registeredAt = 0;
	protected ?int $executedAt = null;
	protected ?string $result = null;

	public function __construct() {
		$this->addType('reference', Types::STRING);
		$this->addType('decidedOn', Types::STRING);
		$this->addType('decidedBy', Types::STRING);
		$this->addType('recordIds', Types::TEXT);
		$this->addType('registeredBy', Types::STRING);
		$this->addType('registeredAt', Types::BIGINT);
		$this->addType('executedAt', Types::BIGINT);
		$this->addType('result', Types::TEXT);
	}

	/** @return list<string> */
	public function recordIdList(): array {
		$ids = json_decode($this->recordIds, true);
		return is_array($ids) ? array_values(array_map('strval', $ids)) : [];
	}
}
