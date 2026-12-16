<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Stubs of private core classes the storage wrapper builds on. The real classes
// ship with Nextcloud server; these only carry the signatures used by the app.

namespace OC\Files\Storage\Wrapper {
	use OCP\Files\Storage\IStorage;

	class Wrapper {
		protected IStorage $storage;

		/** @param array<string, mixed> $parameters */
		public function __construct(array $parameters) {
			$this->storage = $parameters['storage'];
		}

		public function getWrapperStorage(): IStorage {
			return $this->storage;
		}

		public function unlink(string $path): bool {
			return $this->storage->unlink($path);
		}

		public function rmdir(string $path): bool {
			return $this->storage->rmdir($path);
		}

		public function rename(string $source, string $target): bool {
			return $this->storage->rename($source, $target);
		}

		public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
			return true;
		}
	}
}

namespace OC\Files {
	class Filesystem {
		/** @var array<string, array{0: callable, 1: int}> */
		public static array $wrappers = [];

		public static function addStorageWrapper(string $wrapperName, callable $wrapper, int $priority = 50): void {
			self::$wrappers[$wrapperName] = [$wrapper, $priority];
		}
	}
}

namespace OCA\Files_Trashbin\Trash {
	interface ITrashManager {
		public function pauseTrash(): void;

		public function resumeTrash(): void;
	}
}
