<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Listener;

use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Listener\RefreshOnWrite;
use OCA\ArchiefMeta\Listener\RelinkOnCacheChange;
use OCA\ArchiefMeta\Repair\RegisterMetadataFields;
use OCA\ArchiefMeta\Service\MetadataRefresher;
use OCA\ArchiefMeta\Service\MoveTracker;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCA\ArchiefMeta\Storage\IMetadataStore;
use OCP\EventDispatcher\Event;
use OCP\Files\Cache\CacheEntryInsertedEvent;
use OCP\Files\Cache\CacheEntryRemovedEvent;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\Storage\IStorage;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ListenersTest extends TestCase {
	public function testRefreshesWrittenCopiedAndMovedFiles(): void {
		$written = $this->createMock(File::class);
		$copied = $this->createMock(File::class);
		$moved = $this->createMock(File::class);
		$refreshed = [];
		$refresher = $this->createMock(MetadataRefresher::class);
		$refresher->method('refresh')->willReturnCallback(function (File $file) use (&$refreshed): array {
			$refreshed[] = $file;
			return [];
		});
		$listener = new RefreshOnWrite($refresher, $this->createMock(RecordIdService::class), $this->createMock(LoggerInterface::class), new MoveTracker());

		$listener->handle(new NodeWrittenEvent($written));
		$listener->handle(new NodeCopiedEvent($this->createMock(File::class), $copied));
		$listener->handle(new NodeRenamedEvent($this->createMock(File::class), $moved));
		$listener->handle(new NodeWrittenEvent($this->createMock(Folder::class)));
		$listener->handle(new Event());

		$this->assertSame([$written, $copied, $moved], $refreshed);
	}

	public function testEnsuresTheRecordIdBeforeRefreshingAndPassesTheCopySource(): void {
		$written = $this->createMock(File::class);
		$source = $this->createMock(File::class);
		$copied = $this->createMock(File::class);
		$order = [];
		$recordIds = $this->createMock(RecordIdService::class);
		$recordIds->method('ensure')->willReturnCallback(function (File $file, ?File $from = null) use (&$order): ?RecordLink {
			$order[] = ['ensure', $file, $from];
			return null;
		});
		$refresher = $this->createMock(MetadataRefresher::class);
		$refresher->method('refresh')->willReturnCallback(function (File $file) use (&$order): array {
			$order[] = ['refresh', $file, null];
			return [];
		});
		$listener = new RefreshOnWrite($refresher, $recordIds, $this->createMock(LoggerInterface::class), new MoveTracker());

		$listener->handle(new NodeWrittenEvent($written));
		$listener->handle(new NodeCopiedEvent($source, $copied));

		$this->assertSame([
			['ensure', $written, null],
			['refresh', $written, null],
			['ensure', $copied, $source],
			['refresh', $copied, null],
		], $order);
	}

	public function testAFailingRecordIdStillRefreshes(): void {
		$recordIds = $this->createMock(RecordIdService::class);
		$recordIds->method('ensure')->willThrowException(new \RuntimeException('db down'));
		$refresher = $this->createMock(MetadataRefresher::class);
		$refresher->expects($this->once())->method('refresh');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		(new RefreshOnWrite($refresher, $recordIds, $logger, new MoveTracker()))->handle(new NodeWrittenEvent($this->createMock(File::class)));
	}

	public function testCacheInsertOfAFileTriesToRelink(): void {
		$entry = $this->createMock(ICacheEntry::class);
		$entry->method('getMimeType')->willReturnOnConsecutiveCalls('text/plain', FileInfo::MIMETYPE_FOLDER);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn($entry);
		$storage = $this->createMock(IStorage::class);
		$storage->method('getCache')->willReturn($cache);
		$recordIds = $this->createMock(RecordIdService::class);
		$recordIds->expects($this->once())->method('relinkInserted')->with($storage, 'folderG/g1.txt', 111);
		$recordIds->expects($this->once())->method('handleRemoved')->with($storage, 'folderG/g1.txt', 107, 4);
		$listener = new RelinkOnCacheChange($recordIds, $this->createMock(LoggerInterface::class), new MoveTracker());

		$listener->handle(new CacheEntryInsertedEvent($storage, 'folderG/g1.txt', 111, 4));
		$listener->handle(new CacheEntryInsertedEvent($storage, 'folderG', 110, 4));
		$listener->handle(new CacheEntryRemovedEvent($storage, 'folderG/g1.txt', 107, 4));
		$listener->handle(new Event());
	}

	public function testCacheListenerNeverThrows(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getCache')->willThrowException(new \RuntimeException('no cache'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		(new RelinkOnCacheChange($this->createMock(RecordIdService::class), $logger, new MoveTracker()))->handle(new CacheEntryInsertedEvent($storage, 'a.txt', 1, 4));
	}

	public function testFailureNeverBlocksTheFileOperation(): void {
		$refresher = $this->createMock(MetadataRefresher::class);
		$refresher->method('refresh')->willThrowException(new \RuntimeException('S3 down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		(new RefreshOnWrite($refresher, $this->createMock(RecordIdService::class), $logger, new MoveTracker()))->handle(new NodeWrittenEvent($this->createMock(File::class)));
	}

	public function testRepairStepRegistersFields(): void {
		$store = $this->createMock(IMetadataStore::class);
		$store->expects($this->once())->method('registerFields');
		$step = new RegisterMetadataFields($store);

		$step->run($this->createMock(IOutput::class));
		$this->assertNotSame('', $step->getName());
	}
}
