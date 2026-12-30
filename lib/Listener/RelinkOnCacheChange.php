<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Listener;

use OCA\ArchiefMeta\Service\RecordIdService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Cache\CacheEntryInsertedEvent;
use OCP\Files\Cache\CacheEntryRemovedEvent;
use OCP\Files\FileInfo;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Follows a record when Nextcloud drops a file cache entry and adds the same
 * object again under a new file ID, as after a refused folder delete on S3 or a
 * rescan. Both events try, so the order in which core sends them does not matter.
 *
 * @template-implements IEventListener<Event>
 */
class RelinkOnCacheChange implements IEventListener {
	public function __construct(
		private RecordIdService $recordIds,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		try {
			if ($event instanceof CacheEntryInsertedEvent) {
				$entry = $event->getStorage()->getCache()->get($event->getFileId());
				if ($entry !== false && $entry->getMimeType() !== FileInfo::MIMETYPE_FOLDER) {
					$this->recordIds->relinkInserted($event->getStorage(), $event->getPath(), $event->getFileId());
				}
			} elseif ($event instanceof CacheEntryRemovedEvent) {
				$this->recordIds->handleRemoved($event->getStorage(), $event->getPath(), $event->getFileId(), $event->getStorageId());
			}
		} catch (Throwable $e) {
			$this->logger->warning('archiefmeta: following a record after a file cache change failed', ['exception' => $e]);
		}
	}
}
