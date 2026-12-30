<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Storage;

use OC\Files\Storage\Wrapper\Wrapper;
use OCA\ArchiefMeta\Retention\DeletionGuard;
use OCP\Files\Storage\IStorage;

/**
 * Storage wrapper that asks the storage for its own lock before a deletion.
 *
 * A maintainer confirmed (nextcloud/server#66498) that a storage wrapper may refuse
 * with OCP\Files\ForbiddenException and that its message reaches WebDAV clients,
 * so no core change is needed. Covers delete of a file, delete of a folder, the
 * move into the trash bin and, on a mount whose key is the path, a rename (which
 * on S3 is a copy followed by a delete of the locked object).
 */
class StorageLockWrapper extends Wrapper {
	private DeletionGuard $guard;
	private bool $keyIsPath;

	/**
	 * @param array{storage: IStorage, guard: DeletionGuard, keyIsPath?: bool} $parameters
	 */
	public function __construct(array $parameters) {
		parent::__construct($parameters);
		$this->guard = $parameters['guard'];
		$this->keyIsPath = (bool)($parameters['keyIsPath'] ?? false);
	}

	#[\Override]
	public function unlink(string $path): bool {
		$this->guard->assertDeletable($this->getWrapperStorage(), $path, 'delete');
		return parent::unlink($path);
	}

	#[\Override]
	public function rmdir(string $path): bool {
		$this->guard->assertDeletable($this->getWrapperStorage(), $path, 'delete');
		return parent::rmdir($path);
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		if ($this->keyIsPath || self::intoTrash($target)) {
			$this->guard->assertDeletable($this->getWrapperStorage(), $source, self::intoTrash($target) ? 'move-to-trash' : 'rename');
		}
		return parent::rename($source, $target);
	}

	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		if ($sourceStorage !== $this) {
			$this->guard->assertDeletable($sourceStorage, $sourceInternalPath, self::intoTrash($targetInternalPath) ? 'move-to-trash' : 'move');
		}
		return parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	private static function intoTrash(string $target): bool {
		return str_starts_with(ltrim($target, '/'), 'files_trashbin/');
	}
}
