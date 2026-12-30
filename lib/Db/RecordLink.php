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
 * Links a durable record ID to the file that currently holds the record.
 *
 * The storage and internal path are the last known location. They let a record
 * be found again when its file ID disappeared but the object is still there.
 *
 * @method string getRecordId()
 * @method void setRecordId(string $recordId)
 * @method int getFileId()
 * @method void setFileId(int $fileId)
 * @method int getStorageId()
 * @method void setStorageId(int $storageId)
 * @method string getPath()
 * @method void setPath(string $path)
 * @method string getCarrier()
 * @method void setCarrier(string $carrier)
 * @method string getTagState()
 * @method void setTagState(string $tagState)
 * @method string getState()
 * @method void setState(string $state)
 * @method string|null getCopiedFrom()
 * @method void setCopiedFrom(?string $copiedFrom)
 * @method int|null getRelinkedFrom()
 * @method void setRelinkedFrom(?int $relinkedFrom)
 * @method int|null getRelinkedAt()
 * @method void setRelinkedAt(?int $relinkedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class RecordLink extends Entity {
	protected string $recordId = '';
	protected int $fileId = 0;
	protected int $storageId = 0;
	protected string $path = '';
	protected string $carrier = '';
	protected string $tagState = '';
	protected string $state = '';
	protected ?string $copiedFrom = null;
	protected ?int $relinkedFrom = null;
	protected ?int $relinkedAt = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('recordId', Types::STRING);
		$this->addType('fileId', Types::BIGINT);
		$this->addType('storageId', Types::BIGINT);
		$this->addType('path', Types::STRING);
		$this->addType('carrier', Types::STRING);
		$this->addType('tagState', Types::STRING);
		$this->addType('state', Types::STRING);
		$this->addType('copiedFrom', Types::STRING);
		$this->addType('relinkedFrom', Types::BIGINT);
		$this->addType('relinkedAt', Types::BIGINT);
		$this->addType('createdAt', Types::BIGINT);
		$this->addType('updatedAt', Types::BIGINT);
	}
}
