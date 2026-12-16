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
 * Remembers the file IDs and mount points under a node just before it is moved.
 *
 * Nextcloud moves across storages as a copy plus a delete. Depending on the
 * version the file keeps its file ID or gets a new one, and the new object does
 * not carry the tags of the old one. The IDs and mount points are recorded before
 * the move, by path relative to the moved node, and taken back after it, so the
 * record can follow its file and be written onto the new object.
 */
class MoveTracker {
	private const MAX_FILES = 10000;

	/** @var array<string, array<string, array{0: int, 1: string}>> source path => relative path => [file ID, mount point] */
	private array $pending = [];

	public function remember(Node $source): void {
		try {
			$this->pending[$source->getPath()] = $this->fileIds($source);
		} catch (Throwable) {
		}
	}

	/**
	 * @return array<string, array{0: int, 1: string}> relative path ('' for the node itself) => [old file ID, old mount point]
	 */
	public function take(string $sourcePath): array {
		$ids = $this->pending[$sourcePath] ?? [];
		unset($this->pending[$sourcePath]);
		return $ids;
	}

	/** The mount point a node lives on; it changes when a move crosses storages. */
	public static function mountOf(Node $node): string {
		try {
			return $node->getMountPoint()->getMountPoint();
		} catch (Throwable) {
			return '';
		}
	}

	/**
	 * @return array<string, array{0: int, 1: string}>
	 */
	private function fileIds(Node $node): array {
		if ($node instanceof File) {
			return ['' => [$node->getId(), self::mountOf($node)]];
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
					$ids[$relative] = [$child->getId(), self::mountOf($child)];
				}
			}
		}
		return $ids;
	}
}
