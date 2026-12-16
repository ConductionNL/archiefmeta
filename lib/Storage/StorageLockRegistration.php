<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Storage;

use OC\Files\Filesystem;
use OCA\ArchiefMeta\Retention\DeletionGuard;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;

/**
 * Puts StorageLockWrapper around S3 storages: primary object storage and
 * files_external S3 mounts. Other storages are left alone. The wrapper sits outside
 * the trash bin wrapper (low priority is applied last), so a user's delete is
 * checked before the trash bin moves anything.
 */
class StorageLockRegistration {
	public const WRAPPER = 'archiefmeta_storage_lock';
	public const PRIORITY = -10;

	public function __construct(
		private DeletionGuard $guard,
	) {
	}

	public function register(): void {
		if (!$this->guard->enabled()) {
			return;
		}
		Filesystem::addStorageWrapper(self::WRAPPER, fn (string $mountPoint, IStorage $storage, IMountPoint $mount): object => $this->wrap($storage), self::PRIORITY);
	}

	/** The storage, wrapped when it is an S3 storage. */
	public function wrap(IStorage $storage): object {
		$kind = self::kind($storage);
		if ($kind === null) {
			return $storage;
		}
		return new StorageLockWrapper(['storage' => $storage, 'guard' => $this->guard, 'keyIsPath' => $kind === 'path']);
	}

	/**
	 * 'object' for object storage (key follows the file ID), 'path' for an S3 mount
	 * (key is the path), null for anything else. Core's S3 classes are private, so
	 * they are recognised by the methods they expose.
	 */
	public static function kind(object $storage): ?string {
		while (method_exists($storage, 'getWrapperStorage')) {
			$inner = $storage->getWrapperStorage();
			if (!is_object($inner)) {
				return null;
			}
			$storage = $inner;
		}
		if (method_exists($storage, 'getObjectStore') && method_exists($storage, 'getURN')) {
			$store = $storage->getObjectStore();
			return is_object($store) && method_exists($store, 'getConnection') ? 'object' : null;
		}
		if (method_exists($storage, 'getConnection') && method_exists($storage, 'getBucket')) {
			return 'path';
		}
		return null;
	}
}
