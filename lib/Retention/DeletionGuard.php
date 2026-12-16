<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Retention;

use DateTimeImmutable;
use OCA\ArchiefMeta\AppInfo\Application;
use OCA\ArchiefMeta\Db\RecordLinkMapper;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\ForbiddenException;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Throwable;

/**
 * Refuses a deletion when the storage itself holds a lock on the object.
 *
 * Nextcloud deletes on S3 without a version ID, so S3 Object Lock never refuses:
 * it writes a delete marker and Nextcloud reports success while the bytes stay.
 * This guard asks the storage first (GetObjectRetention, GetObjectLegalHold on the
 * current version) and throws ForbiddenException with the reason, which reaches
 * WebDAV clients. A folder is refused when any object in it is locked, before
 * anything is deleted. Objects without a lock behave exactly as before.
 *
 * Off by default; the admin enables it with the app config key storage_lock_enabled.
 */
class DeletionGuard {
	public const CONFIG_ENABLED = 'storage_lock_enabled';
	private const DIRECTORY = 'httpd/unix-directory';
	private const MAX_OBJECTS = 10000;

	/** @var array<string, true> objects a destruction decision may delete now */
	private array $allowed = [];
	private ?IL10N $l = null;

	public function __construct(
		private IAppConfig $appConfig,
		private S3ObjectLocator $locator,
		private StorageLockReader $reader,
		private RecordLinkMapper $records,
		private RetentionLog $log,
		private ITimeFactory $time,
		private IUserSession $userSession,
		private IFactory $l10nFactory,
	) {
	}

	public function enabled(): bool {
		try {
			return $this->appConfig->getValueBool(Application::APP_ID, self::CONFIG_ENABLED, false);
		} catch (Throwable) {
			return false;
		}
	}

	/** Lets a registered destruction delete this object, for the rest of the request. */
	public function allow(string $bucket, string $key): void {
		$this->allowed[$bucket . "\0" . $key] = true;
	}

	public function disallow(string $bucket, string $key): void {
		unset($this->allowed[$bucket . "\0" . $key]);
	}

	/**
	 * @throws ForbiddenException when an object at or below the path is locked by the storage
	 */
	public function assertDeletable(object $storage, string $path, string $operation): void {
		if (!$this->enabled()) {
			return;
		}
		$now = $this->time->now();
		$checked = 0;
		foreach ($this->files($storage, $path) as [$filePath, $fileId]) {
			$location = $this->locator->locateIn($storage, $filePath, $fileId);
			if ($location === null || isset($this->allowed[$location->bucket . "\0" . $location->key])) {
				continue;
			}
			if (++$checked > self::MAX_OBJECTS) {
				$this->refuse($storage, $path, $filePath, $fileId, $operation, null, $this->l10n()->t('%s holds too many objects to check for a storage lock', [$this->name($path)]));
			}
			try {
				$lock = $this->reader->read($location->client, $location->bucket, $location->key);
			} catch (StorageLockUnreadable $e) {
				$this->refuse($storage, $path, $filePath, $fileId, $operation, null, $this->l10n()->t('%s cannot be deleted now: the storage could not be asked whether it is locked', [$this->name($filePath)]), $e->getMessage());
			}
			if ($lock !== null && $lock->protects($now)) {
				$this->refuse($storage, $path, $filePath, $fileId, $operation, $lock, $this->reason($filePath, $lock));
			}
		}
	}

	/** The translated reason a locked object cannot be deleted. */
	public function reason(string $path, StorageLock $lock): string {
		$l = $this->l10n();
		if ($lock->legalHold) {
			return $l->t('%s is under legal hold and cannot be deleted', [$this->name($path)]);
		}
		$date = $lock->retainUntil === null ? '' : (string)$l->l('date', $lock->retainUntil->getTimestamp());
		return $l->t('%1$s is protected by the storage until %2$s and cannot be deleted', [$this->name($path), $date]);
	}

	/**
	 * @return never
	 * @throws ForbiddenException
	 */
	private function refuse(object $storage, string $path, string $filePath, int $fileId, string $operation, ?StorageLock $lock, string $reason, ?string $error = null): void {
		$this->log->write('deletion-refused', $reason, [
			'recordId' => $this->recordId($fileId),
			'path' => $filePath,
			'requestedPath' => $path,
			'operation' => $operation,
			'storage' => $this->storageId($storage),
			'user' => $this->userSession->getUser()?->getUID(),
			'fileId' => $fileId,
			'error' => $error,
		] + ($lock?->toLog() ?? []), true);
		throw new ForbiddenException($reason, false);
	}

	/**
	 * Files at or below a path, from the file cache, as [internal path, file ID].
	 *
	 * @return iterable<array{0: string, 1: int}>
	 */
	private function files(object $storage, string $path): iterable {
		if (!method_exists($storage, 'getCache')) {
			return;
		}
		$cache = $storage->getCache();
		$entry = $cache->get($path);
		if ($entry === false || $entry === null) {
			return;
		}
		$queue = [$entry];
		while (($current = array_shift($queue)) !== null) {
			if ($current->getMimeType() !== self::DIRECTORY) {
				yield [(string)$current->getPath(), (int)$current->getId()];
				continue;
			}
			foreach ($cache->getFolderContentsById((int)$current->getId()) as $child) {
				$queue[] = $child;
			}
		}
	}

	private function recordId(int $fileId): ?string {
		try {
			return $this->records->findByFileId($fileId)?->getRecordId();
		} catch (Throwable) {
			return null;
		}
	}

	private function storageId(object $storage): ?string {
		try {
			return method_exists($storage, 'getId') ? (string)$storage->getId() : null;
		} catch (Throwable) {
			return null;
		}
	}

	private function name(string $path): string {
		$name = basename($path);
		return $name === '' ? '/' : $name;
	}

	private function l10n(): IL10N {
		return $this->l ??= $this->l10nFactory->get(Application::APP_ID);
	}

	/** Exposed for tests and the destruction run. */
	public function now(): DateTimeImmutable {
		return $this->time->now();
	}
}
