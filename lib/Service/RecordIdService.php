<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Service;

use OCA\ArchiefMeta\AppInfo\Application;
use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Db\RecordLinkMapper;
use OCA\ArchiefMeta\Model\Field;
use OCA\ArchiefMeta\Model\FieldValue;
use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Model\Source;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocation;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocator;
use OCA\ArchiefMeta\Source\S3\S3RecordTag;
use OCA\ArchiefMeta\Storage\IMetadataStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IAppConfig;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Throwable;
use WeakMap;

/**
 * Gives every file a durable record ID and keeps it pointing at the current file.
 *
 * The ID lives in three places. The lookup table is the authority inside
 * Nextcloud and is written first, so a failing storage never loses an ID. The
 * S3 object tag travels with the object, so the ID can be read back when
 * Nextcloud gives the same object a new file ID. The file metadata exposes it
 * read-only to clients.
 *
 * Rules:
 * - a file that has an ID keeps it, whatever its storage tag says;
 * - a file without an ID whose object carries an ID that belongs to a file that
 *   no longer exists takes that ID over (re-link);
 * - a file whose object carries the ID of another file that still exists, or
 *   that was just copied, gets a new ID (a copy is a new record);
 * - a file whose object carries an ID this instance never saw adopts it.
 */
class RecordIdService {
	public const CONFIG_BRON = 'record_id_bron';

	/** @var WeakMap<RecordLink, true> links created in this request and not inserted yet */
	private WeakMap $unsaved;

	public function __construct(
		private RecordLinkMapper $mapper,
		private RecordIdGenerator $generator,
		private S3ObjectLocator $locator,
		private S3RecordTag $tag,
		private IMetadataStore $store,
		private IRootFolder $rootFolder,
		private ITimeFactory $timeFactory,
		private IAppConfig $appConfig,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
		$this->unsaved = new WeakMap();
	}

	/**
	 * Makes sure a file has a record ID and that its storage carries it.
	 *
	 * Called after a write, move or copy. For a copy, give the source so the new
	 * record notes where it came from. For a move that gave the file a new file ID
	 * (a move across storages), give the old file ID so the record moves along.
	 *
	 * @return RecordLink|null null for folders and files without an ID
	 */
	public function ensure(Node $node, ?Node $copiedFrom = null, ?int $movedFrom = null): ?RecordLink {
		if (!$node instanceof File || $node->getId() <= 0) {
			return null;
		}
		$fileId = $node->getId();
		$location = $this->locator->locate($node);
		[$tagged, $readable] = $this->readTag($location);

		$link = $this->mapper->findByFileId($fileId);
		if ($link === null && $movedFrom !== null && $movedFrom !== $fileId) {
			$link = $this->followMove($movedFrom, $fileId);
		}
		if ($link === null) {
			$link = $this->linkFor($fileId, $tagged, $copiedFrom !== null)
				?? $this->newLink($fileId, $this->sourceRecordOf($copiedFrom) ?? $tagged);
			if (isset($this->unsaved[$link])) {
				$this->logger->info('archiefmeta: record {record} assigned to file {fileId}', [
					'record' => $link->getRecordId(),
					'recordId' => $link->getRecordId(),
					'fileId' => $fileId,
					'copiedFrom' => $link->getCopiedFrom(),
				]);
			}
		}

		$where = $this->mapper->locationOf($fileId);
		if ($where !== null) {
			$link->setStorageId($where['storage']);
			$link->setPath($where['path']);
		}
		$link->setState(RecordId::STATE_LINKED);
		$link->setCarrier($location === null ? RecordId::CARRIER_NEXTCLOUD : RecordId::CARRIER_S3_TAG);
		$link = $this->persist($link);

		$this->carry($link, $location, $readable && $tagged === $link->getRecordId());
		$this->storeMetadata($link);
		return $link;
	}

	/**
	 * Handles a new file cache entry: when the object behind it carries the ID of a
	 * file that is gone, the record moves to this entry.
	 *
	 * This is what keeps a record when Nextcloud forgets a file and finds the same
	 * object again under a new file ID, as after a refused folder delete or a rescan.
	 * Primary object storage is skipped: its object key is the file ID, so a new file
	 * ID is always a new object.
	 */
	public function relinkInserted(mixed $storage, string $path, int $fileId): ?RecordLink {
		if ($this->mapper->findByFileId($fileId) !== null) {
			return null;
		}
		$location = $this->locator->locateIn($storage, $path, $fileId);
		if ($location === null || $location->keyFollowsFileId) {
			return null;
		}
		[$tagged] = $this->readTag($location);
		if ($tagged === null) {
			return null;
		}
		$link = $this->linkFor($fileId, $tagged, false);
		if ($link === null) {
			return null;
		}
		$where = $this->mapper->locationOf($fileId);
		if ($where !== null) {
			$link->setStorageId($where['storage']);
			$link->setPath($where['path']);
		}
		$link->setState(RecordId::STATE_LINKED);
		$link->setCarrier(RecordId::CARRIER_S3_TAG);
		$link->setTagState(RecordId::TAG_OK);
		$link = $this->persist($link);
		$this->storeMetadata($link);
		return $link;
	}

	/**
	 * Handles a removed file cache entry. When the same object is already back
	 * under a new file ID the record moves there; otherwise it is marked missing.
	 */
	public function handleRemoved(mixed $storage, string $path, int $fileId, int $storageId): void {
		$link = $this->mapper->findByFileId($fileId);
		if ($link === null) {
			return;
		}
		$newFileId = $this->mapper->fileIdAt($storageId, $path);
		if ($newFileId !== null && $newFileId !== $fileId) {
			$location = $this->locator->locateIn($storage, $path, $newFileId);
			if ($location !== null && !$location->keyFollowsFileId && $this->readTag($location)[0] === $link->getRecordId()) {
				$this->moveTo($link, $newFileId, $storageId, $path);
				return;
			}
		}
		$link->setState(RecordId::STATE_MISSING);
		$link->setUpdatedAt($this->timeFactory->getTime());
		$this->mapper->update($link);
	}

	/**
	 * Finds the record and the file that holds it now.
	 *
	 * When the stored file ID is gone, the file now at the last known place is
	 * checked: if its object carries this record ID, the record is re-linked to it.
	 *
	 * @return RecordLink|null null when the ID is unknown; a link in state
	 *                         "missing" when no file holds the record any more
	 */
	public function resolve(string $recordId): ?RecordLink {
		$recordId = RecordId::normalise($recordId);
		$link = $recordId === null ? null : $this->mapper->findByRecordId($recordId);
		if ($link === null) {
			return null;
		}
		if ($this->mapper->fileExists($link->getFileId())) {
			if ($link->getState() !== RecordId::STATE_LINKED) {
				$link->setState(RecordId::STATE_LINKED);
				$link = $this->persist($link);
			}
			return $link;
		}

		$candidate = $this->mapper->fileIdAt($link->getStorageId(), $link->getPath());
		$node = $candidate === null ? null : $this->rootFolder->getFirstNodeById($candidate);
		if ($candidate !== null && $node instanceof File && $this->readTag($this->locator->locate($node))[0] === $link->getRecordId()) {
			$this->moveTo($link, $candidate, $link->getStorageId(), $link->getPath());
			return $link;
		}

		if ($link->getState() !== RecordId::STATE_MISSING) {
			$link->setState(RecordId::STATE_MISSING);
			$link = $this->persist($link);
		}
		return $link;
	}

	/**
	 * The record linked to a file, or null when it has none yet.
	 */
	public function forFile(int $fileId): ?RecordLink {
		return $this->mapper->findByFileId($fileId);
	}

	/**
	 * The organisation or system named as identificatieBron of every record ID.
	 */
	public function bron(): string {
		$bron = trim($this->appConfig->getValueString(Application::APP_ID, self::CONFIG_BRON, ''));
		if ($bron !== '') {
			return $bron;
		}
		$instanceId = $this->config->getSystemValueString('instanceid', '');
		return 'Nextcloud archiefmeta' . ($instanceId === '' ? '' : ' (' . $instanceId . ')');
	}

	/**
	 * The record as an identificatie value with its own bron.
	 */
	public function toFieldValue(RecordLink $link): FieldValue {
		$details = array_filter([
			'identificatieBron' => $this->bron(),
			'carrier' => $link->getCarrier(),
			'tagState' => $link->getCarrier() === RecordId::CARRIER_S3_TAG ? $link->getTagState() : '',
			'copiedFrom' => (string)$link->getCopiedFrom(),
			'relinkedFrom' => $link->getRelinkedFrom() === null ? '' : (string)$link->getRelinkedFrom(),
		], static fn (string $value): bool => $value !== '');
		$at = $this->timeFactory->now()->setTimestamp($link->getUpdatedAt() > 0 ? $link->getUpdatedAt() : $this->timeFactory->getTime());
		return new FieldValue(Field::Identificatie, [$link->getRecordId()], Source::RecordId, $at, $details);
	}

	/**
	 * The existing record a file without an ID should take, or null when it needs a new one.
	 */
	private function linkFor(int $fileId, ?string $tagged, bool $copied): ?RecordLink {
		if ($tagged === null) {
			return null;
		}
		$existing = $this->mapper->findByRecordId($tagged);
		if ($existing === null) {
			return $copied ? null : $this->newLink($fileId, null, $tagged);
		}
		if ($copied || $existing->getFileId() === $fileId || $this->mapper->fileExists($existing->getFileId())) {
			return null;
		}
		$this->logger->info('archiefmeta: record {record} moves from file {old} to file {new}', [
			'record' => $tagged,
			'old' => $existing->getFileId(),
			'new' => $fileId,
		]);
		$existing->setRelinkedFrom($existing->getFileId());
		$existing->setRelinkedAt($this->timeFactory->getTime());
		$existing->setFileId($fileId);
		return $existing;
	}

	/**
	 * The record of a file that a move across storages gave a new file ID.
	 *
	 * Nextcloud moves across storages as a copy plus a delete, so the file arrives
	 * with a new file ID. Unlike a real copy, it keeps its record.
	 */
	private function followMove(int $movedFrom, int $fileId): ?RecordLink {
		$link = $this->mapper->findByFileId($movedFrom);
		if ($link === null) {
			return null;
		}
		$this->logger->info('archiefmeta: record {record} moves with its file from file {old} to file {new} (move across storages)', [
			'record' => $link->getRecordId(),
			'recordId' => $link->getRecordId(),
			'old' => $movedFrom,
			'new' => $fileId,
		]);
		$link->setRelinkedFrom($movedFrom);
		$link->setRelinkedAt($this->timeFactory->getTime());
		$link->setFileId($fileId);
		return $link;
	}

	private function newLink(int $fileId, ?string $copiedFrom, ?string $recordId = null): RecordLink {
		$now = $this->timeFactory->getTime();
		$link = new RecordLink();
		$link->setRecordId($recordId ?? $this->generator->generate());
		$link->setFileId($fileId);
		$link->setCopiedFrom($copiedFrom);
		$link->setTagState(RecordId::TAG_NONE);
		$link->setCreatedAt($now);
		$this->unsaved[$link] = true;
		return $link;
	}

	private function moveTo(RecordLink $link, int $fileId, int $storageId, string $path): void {
		$this->logger->info('archiefmeta: record {record} moves from file {old} to file {new}', [
			'record' => $link->getRecordId(),
			'old' => $link->getFileId(),
			'new' => $fileId,
		]);
		$link->setRelinkedFrom($link->getFileId());
		$link->setRelinkedAt($this->timeFactory->getTime());
		$link->setFileId($fileId);
		$link->setStorageId($storageId);
		$link->setPath($path);
		$link->setState(RecordId::STATE_LINKED);
		$link = $this->persist($link);
		$this->storeMetadata($link);
	}

	/**
	 * Writes the tag when the current version lacks it. A failure is recorded and
	 * logged; the ID stays in the table and is written again on the next change or refresh.
	 */
	private function carry(RecordLink $link, ?S3ObjectLocation $location, bool $alreadyTagged): void {
		if ($location === null) {
			$state = RecordId::TAG_NONE;
		} elseif ($alreadyTagged) {
			$state = RecordId::TAG_OK;
		} else {
			try {
				$this->tag->write($location, $link->getRecordId());
				$state = RecordId::TAG_OK;
			} catch (Throwable $e) {
				$state = RecordId::TAG_FAILED;
				$this->logger->warning('archiefmeta: could not tag {bucket}/{key} with record {record}', [
					'bucket' => $location->bucket,
					'key' => $location->key,
					'record' => $link->getRecordId(),
					'exception' => $e,
				]);
			}
		}
		if ($link->getTagState() !== $state) {
			$link->setTagState($state);
			$this->persist($link);
		}
	}

	/**
	 * @return array{0: string|null, 1: bool} the record ID on the object, and whether the tags could be read
	 */
	private function readTag(?S3ObjectLocation $location): array {
		if ($location === null) {
			return [null, false];
		}
		try {
			return [$this->tag->read($location), true];
		} catch (Throwable $e) {
			$this->logger->warning('archiefmeta: could not read the record ID tag of {bucket}/{key}', [
				'bucket' => $location->bucket,
				'key' => $location->key,
				'exception' => $e,
			]);
			return [null, false];
		}
	}

	private function sourceRecordOf(?Node $source): ?string {
		if ($source === null || $source->getId() <= 0) {
			return null;
		}
		return $this->mapper->findByFileId($source->getId())?->getRecordId();
	}

	/**
	 * Inserts or updates a link. When a concurrent request inserted the same file
	 * first, that row wins and is returned.
	 */
	private function persist(RecordLink $link): RecordLink {
		$link->setUpdatedAt($this->timeFactory->getTime());
		if (!isset($this->unsaved[$link])) {
			return $this->mapper->update($link);
		}
		unset($this->unsaved[$link]);
		try {
			return $this->mapper->insert($link);
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return $this->mapper->findByFileId($link->getFileId()) ?? throw $e;
		}
	}

	private function storeMetadata(RecordLink $link): void {
		try {
			$this->store->saveRecordId($link->getFileId(), $this->toFieldValue($link));
		} catch (Throwable $e) {
			$this->logger->warning('archiefmeta: could not store record {record} as metadata of file {fileId}', [
				'record' => $link->getRecordId(),
				'fileId' => $link->getFileId(),
				'exception' => $e,
			]);
		}
	}
}
