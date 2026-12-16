<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Service;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use Throwable;

/**
 * Remembers the file IDs under a node just before it is moved.
 *
 * Nextcloud moves across storages as a copy plus a delete, so every file arrives
 * with a new file ID and the after-move event can no longer tell which file was
 * which. The IDs are recorded before the move, by path relative to the moved node,
 * and taken back after it.
 */
class MoveTracker {
	private const MAX_FILES = 10000;

	/** @var array<string, array<string, int>> source path => relative path => file ID */
	private array $pending = [];

	public function remember(Node $source): void {
		try {
			$this->pending[$source->getPath()] = $this->fileIds($source);
		} catch (Throwable) {
		}
	}

	/**
	 * @return array<string, int> relative path ('' for the node itself) => old file ID
	 */
	public function take(string $sourcePath): array {
		$ids = $this->pending[$sourcePath] ?? [];
		unset($this->pending[$sourcePath]);
		return $ids;
	}

	/**
	 * @return array<string, int>
	 */
	private function fileIds(Node $node): array {
		if ($node instanceof File) {
			return ['' => $node->getId()];
		}
		if (!$node instanceof Folder) {
			return [];
		}
		$ids = [];
		$queue = [[$node, '']];
		while (($item = array_shift($queue)) !== null && count($ids) < self::MAX_FILES) {
			[$folder, $prefix] = $item;
			foreach ($folder->getDirectoryListing() as $child) {
				$relative = $prefix . $child->getName();
				if ($child instanceof Folder) {
					$queue[] = [$child, $relative . '/'];
				} elseif ($child instanceof File) {
					$ids[$relative] = $child->getId();
				}
			}
		}
		return $ids;
	}
}
