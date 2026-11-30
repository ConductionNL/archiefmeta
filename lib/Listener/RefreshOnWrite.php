<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Listener;

use OCA\ArchiefMeta\Service\MetadataRefresher;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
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
		} elseif ($event instanceof NodeRenamedEvent) {
			$node = $event->getTarget();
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
