<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Retention;

use Aws\S3\S3ClientInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use OCA\ArchiefMeta\Db\DestructionDecision;
use OCA\ArchiefMeta\Db\DestructionDecisionMapper;
use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocator;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Throwable;

/**
 * Registers destruction decisions and carries them out.
 *
 * Carrying out a decision deletes, for each record it covers, every version of the
 * object in the storage with the separate destruction account (bypassing GOVERNANCE
 * retention), and removes the file from Nextcloud without a trash bin copy. A record
 * in COMPLIANCE mode before its retain-until date, or under legal hold, is refused
 * with the reason and nothing of it is deleted. Never more than the decision covers.
 */
class DestructionService {
	public const RESULT_DESTROYED = 'destroyed';
	public const RESULT_REFUSED = 'refused';
	public const RESULT_FAILED = 'failed';
	private const TRASH_MANAGER = 'OCA\Files_Trashbin\Trash\ITrashManager';

	public function __construct(
		private DestructionDecisionMapper $decisions,
		private RecordIdService $recordIds,
		private IRootFolder $rootFolder,
		private S3ObjectLocator $locator,
		private StorageLockReader $reader,
		private DestructionClientFactory $clients,
		private DeletionGuard $guard,
		private RetentionLog $log,
		private ITimeFactory $time,
		private ContainerInterface $container,
	) {
	}

	/**
	 * @param list<string> $recordIds
	 */
	public function register(string $reference, string $decidedOn, string $decidedBy, array $recordIds, string $registeredBy): DestructionDecision {
		$reference = trim($reference);
		if ($reference === '' || trim($decidedBy) === '') {
			throw new InvalidArgumentException('A destruction decision needs a reference and who took it');
		}
		$date = DateTimeImmutable::createFromFormat('!Y-m-d', $decidedOn);
		if ($date === false || $date->format('Y-m-d') !== $decidedOn) {
			throw new InvalidArgumentException('The decision date must be YYYY-MM-DD');
		}
		$ids = [];
		foreach ($recordIds as $id) {
			$normal = RecordId::normalise($id);
			if ($normal === null) {
				throw new InvalidArgumentException('Not a record ID: ' . $id);
			}
			$ids[$normal] = $normal;
		}
		if ($ids === []) {
			throw new InvalidArgumentException('A destruction decision covers at least one record ID');
		}
		if ($this->decisions->findByReference($reference) !== null) {
			throw new InvalidArgumentException('A decision with reference ' . $reference . ' is already registered');
		}

		$decision = new DestructionDecision();
		$decision->setReference($reference);
		$decision->setDecidedOn($decidedOn);
		$decision->setDecidedBy(trim($decidedBy));
		$decision->setRecordIds(json_encode(array_values($ids), JSON_THROW_ON_ERROR));
		$decision->setRegisteredBy($registeredBy);
		$decision->setRegisteredAt($this->time->getTime());
		$decision = $this->decisions->insert($decision);

		$this->log->write('destruction-decision-registered', 'destruction decision ' . $reference . ' registered', [
			'decision' => $reference,
			'decidedOn' => $decidedOn,
			'decidedBy' => $decision->getDecidedBy(),
			'recordIds' => array_values($ids),
			'user' => $registeredBy,
		]);
		return $decision;
	}

	/** @return list<DestructionDecision> */
	public function list(): array {
		return $this->decisions->findAllDecisions();
	}

	public function find(string $reference): ?DestructionDecision {
		return $this->decisions->findByReference($reference);
	}

	/**
	 * Carries out a registered decision.
	 *
	 * @return list<array{recordId: string, result: string, reason: string, path: ?string, versionsDeleted: int}>
	 */
	public function execute(string $reference, string $user): array {
		$decision = $this->decisions->findByReference($reference);
		if ($decision === null) {
			throw new InvalidArgumentException('No destruction decision with reference ' . $reference);
		}
		$client = $this->clients->create();
		if ($client === null) {
			throw new RuntimeException('No destruction storage account is configured (destruction_s3_key, destruction_s3_secret)');
		}

		$results = [];
		foreach ($decision->recordIdList() as $recordId) {
			$results[] = $this->destroy($client, $recordId, $decision, $user);
		}
		$decision->setExecutedAt($this->time->getTime());
		$decision->setResult(json_encode($results, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		$this->decisions->update($decision);
		return $results;
	}

	/**
	 * @return array{recordId: string, result: string, reason: string, path: ?string, versionsDeleted: int}
	 */
	private function destroy(S3ClientInterface $client, string $recordId, DestructionDecision $decision, string $user): array {
		$context = ['recordId' => $recordId, 'decision' => $decision->getReference(), 'user' => $user];
		$link = $this->recordIds->resolve($recordId);
		$node = ($link !== null && $link->getState() === RecordId::STATE_LINKED) ? $this->rootFolder->getFirstNodeById($link->getFileId()) : null;
		if (!$node instanceof File) {
			return $this->outcome(self::RESULT_FAILED, 'the record is not held by a file in Nextcloud', $context);
		}
		$location = $this->locator->locate($node);
		$context += ['path' => $node->getPath(), 'storage' => $node->getStorage()->getId()];
		if ($location === null) {
			return $this->outcome(self::RESULT_FAILED, 'the file is not stored on S3', $context);
		}
		$context += ['bucket' => $location->bucket, 'key' => $location->key];

		$now = $this->time->now();
		try {
			foreach ($this->versions($client, $location->bucket, $location->key) as $versionId) {
				$lock = $this->reader->read($client, $location->bucket, $location->key, $versionId);
				if ($lock !== null && !$lock->bypassable($now)) {
					$reason = $lock->legalHold
						? 'the object is under legal hold'
						: 'the object is in COMPLIANCE mode until ' . $lock->retainUntilText();
					return $this->outcome(self::RESULT_REFUSED, $reason, $context + $lock->toLog());
				}
			}
		} catch (Throwable $e) {
			return $this->outcome(self::RESULT_FAILED, 'the storage could not be checked: ' . $e->getMessage(), $context);
		}

		$this->guard->allow($location->bucket, $location->key);
		$trash = $this->trashManager();
		try {
			if ($trash !== null) {
				$trash->pauseTrash();
			}
			$node->delete();
		} catch (Throwable $e) {
			return $this->outcome(self::RESULT_FAILED, 'Nextcloud could not remove the file: ' . $e->getMessage(), $context);
		} finally {
			if ($trash !== null) {
				$trash->resumeTrash();
			}
			$this->guard->disallow($location->bucket, $location->key);
		}

		$deleted = 0;
		try {
			foreach ($this->versions($client, $location->bucket, $location->key) as $versionId) {
				$client->deleteObject([
					'Bucket' => $location->bucket,
					'Key' => $location->key,
					'VersionId' => $versionId,
					'BypassGovernanceRetention' => true,
				]);
				$deleted++;
			}
			$left = count($this->versions($client, $location->bucket, $location->key));
		} catch (Throwable $e) {
			return $this->outcome(self::RESULT_FAILED, 'the storage refused to delete a version: ' . $e->getMessage(), $context + ['versionsDeleted' => $deleted], $deleted);
		}
		if ($left > 0) {
			return $this->outcome(self::RESULT_FAILED, $left . ' versions are still in the storage', $context + ['versionsDeleted' => $deleted], $deleted);
		}
		return $this->outcome(self::RESULT_DESTROYED, 'every version of the object is deleted', $context + ['versionsDeleted' => $deleted], $deleted);
	}

	/**
	 * Version IDs (versions and delete markers) of exactly this key.
	 *
	 * @return list<string>
	 */
	private function versions(S3ClientInterface $client, string $bucket, string $key): array {
		$ids = [];
		$args = ['Bucket' => $bucket, 'Prefix' => $key];
		do {
			$page = $client->listObjectVersions($args);
			foreach ([$page['Versions'] ?? [], $page['DeleteMarkers'] ?? []] as $list) {
				foreach (is_array($list) ? $list : [] as $entry) {
					if (($entry['Key'] ?? null) === $key && isset($entry['VersionId'])) {
						$ids[] = (string)$entry['VersionId'];
					}
				}
			}
			$truncated = (bool)($page['IsTruncated'] ?? false);
			$args['KeyMarker'] = $page['NextKeyMarker'] ?? null;
			$args['VersionIdMarker'] = $page['NextVersionIdMarker'] ?? null;
		} while ($truncated && $args['KeyMarker'] !== null);
		return array_values(array_unique($ids));
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array{recordId: string, result: string, reason: string, path: ?string, versionsDeleted: int}
	 */
	private function outcome(string $result, string $reason, array $context, int $deleted = 0): array {
		$this->log->write($result === self::RESULT_DESTROYED ? 'destruction-carried-out' : 'destruction-' . $result, $reason, $context, $result !== self::RESULT_DESTROYED);
		return [
			'recordId' => (string)$context['recordId'],
			'result' => $result,
			'reason' => $reason,
			'path' => isset($context['path']) ? (string)$context['path'] : null,
			'versionsDeleted' => $deleted,
		];
	}

	/** The trash bin, paused during a destruction so no copy is made; null when files_trashbin is off. */
	private function trashManager(): ?ITrashManager {
		try {
			if (interface_exists(self::TRASH_MANAGER) && $this->container->has(self::TRASH_MANAGER)) {
				$manager = $this->container->get(self::TRASH_MANAGER);
				return $manager instanceof ITrashManager ? $manager : null;
			}
		} catch (Throwable) {
		}
		return null;
	}
}
