<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Listener;

use OCA\ArchiefMeta\Service\MetadataRefresher;
use OCA\ArchiefMeta\Service\MoveTracker;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Keeps the record ID on the file and re-reads its archival metadata when a file
 * is written, copied or moved.
 *
 * A write creates a new object version without tags, so the record ID is put on it
 * again. A copy is a new record and gets a new ID. A move can change the S3 object
 * behind a file on an external mount, so the target is tagged and read again.
 * Failures are logged and never block the file operation.
 *
 * @template-implements IEventListener<Event>
 */
class RefreshOnWrite implements IEventListener {
	public function __construct(
		private MetadataRefresher $refresher,
		private RecordIdService $recordIds,
		private LoggerInterface $logger,
		private MoveTracker $moves,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		$source = null;
		if ($event instanceof NodeWrittenEvent) {
			$node = $event->getNode();
		} elseif ($event instanceof NodeCopiedEvent) {
			$node = $event->getTarget();
			$source = $event->getSource();
		} elseif ($event instanceof BeforeNodeRenamedEvent) {
			$this->moves->remember($event->getSource());
			return;
		} elseif ($event instanceof NodeRenamedEvent) {
			$this->moved($event);
			return;
		} else {
			return;
		}

		if (!$node instanceof File) {
			return;
		}

		$this->run('record ID', fn () => $this->recordIds->ensure($node, $source));
		$this->run('refresh', fn () => $this->refresher->refresh($node));
	}

	/**
	 * After a move every file keeps its record. A move within a storage changes
	 * nothing the record depends on. A move across storages may give files new file
	 * IDs and always gives them new objects without tags; the IDs remembered before
	 * the move tell the record where its file went, and the new object is tagged.
	 */
	private function moved(NodeRenamedEvent $event): void {
		$target = $event->getTarget();
		$before = $this->moves->take($this->pathOf($event->getSource()));
		$files = $target instanceof File ? ['' => $target] : ($target instanceof Folder && $before !== [] ? $this->filesUnder($target, $before) : []);
		foreach ($files as $relative => $file) {
			$this->run('record ID', fn () => $this->recordIds->ensure($file, null, $before[$relative][0] ?? null));
			$this->run('refresh', fn () => $this->refresher->refresh($file));
		}
	}

	/**
	 * Files under a moved folder that changed file ID or storage, by path relative to the folder.
	 *
	 * @param array<string, array{0: int, 1: string}> $before
	 * @return array<string, File>
	 */
	private function filesUnder(Folder $folder, array $before): array {
		$files = [];
		foreach ($before as $relative => [$oldId, $oldMount]) {
			try {
				$file = $folder->get($relative);
			} catch (Throwable) {
				continue;
			}
			if ($file instanceof File && ($file->getId() !== $oldId || MoveTracker::mountOf($file) !== $oldMount)) {
				$files[$relative] = $file;
			}
		}
		return $files;
	}

	private function pathOf(Node $node): string {
		try {
			return $node->getPath();
		} catch (Throwable) {
			return '';
		}
	}

	/**
	 * @param callable(): mixed $step
	 */
	private function run(string $name, callable $step): void {
		try {
			$step();
		} catch (Throwable $e) {
			$this->logger->warning('archiefmeta: {step} after file change failed', ['step' => $name, 'exception' => $e]);
		}
	}
}
