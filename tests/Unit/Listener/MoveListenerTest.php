<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Listener;

use OCA\ArchiefMeta\Listener\RefreshOnWrite;
use OCA\ArchiefMeta\Service\MetadataRefresher;
use OCA\ArchiefMeta\Service\MoveTracker;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MoveListenerTest extends TestCase {
	/** @var list<array{0: int, 1: ?int}> */
	private array $ensured = [];

	private function listener(): RefreshOnWrite {
		$recordIds = $this->createMock(RecordIdService::class);
		$recordIds->method('ensure')->willReturnCallback(function (File $file, mixed $copied, ?int $movedFrom) {
			$this->ensured[] = [$file->getId(), $movedFrom];
			return null;
		});
		return new RefreshOnWrite($this->createMock(MetadataRefresher::class), $recordIds, $this->createMock(LoggerInterface::class), new MoveTracker());
	}

	private function file(int $id, string $path, string $mount = '/alice/files/'): File {
		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountPoint')->willReturn($mount);
		$file = $this->createMock(File::class);
		$file->method('getMountPoint')->willReturn($mountPoint);
		$file->method('getId')->willReturn($id);
		$file->method('getPath')->willReturn($path);
		$file->method('getName')->willReturn(basename($path));
		return $file;
	}

	public function testAFileMovedAcrossStoragesPassesItsOldFileId(): void {
		$listener = $this->listener();
		$source = $this->file(11, '/alice/files/a.pdf');
		$listener->handle(new BeforeNodeRenamedEvent($source, $this->file(0, '/alice/files/archive/a.pdf')));
		$listener->handle(new NodeRenamedEvent($source, $this->file(42, '/alice/files/archive/a.pdf')));
		$this->assertSame([[42, 11]], $this->ensured);
	}

	public function testFilesInAFolderMovedAcrossStoragesAreFollowed(): void {
		$listener = $this->listener();
		$sourceFolder = $this->createMock(Folder::class);
		$sourceFolder->method('getPath')->willReturn('/alice/files/dossier');
		$sourceFolder->method('getDirectoryListing')->willReturn([
			$this->file(11, '/alice/files/dossier/a.pdf'),
			$this->file(12, '/alice/files/dossier/kept-id.pdf'),
			$this->file(13, '/alice/files/dossier/untouched.pdf'),
		]);
		$target = $this->createMock(Folder::class);
		$moved = [
			'a.pdf' => $this->file(41, '/alice/files/archive/dossier/a.pdf', '/alice/files/archive/'),
			'kept-id.pdf' => $this->file(12, '/alice/files/archive/dossier/kept-id.pdf', '/alice/files/archive/'),
			'untouched.pdf' => $this->file(13, '/alice/files/dossier2/untouched.pdf'),
		];
		$target->method('get')->willReturnCallback(static fn (string $relative) => $moved[$relative] ?? throw new NotFoundException());

		$listener->handle(new BeforeNodeRenamedEvent($sourceFolder, $target));
		$listener->handle(new NodeRenamedEvent($sourceFolder, $target));
		$this->assertSame([[41, 11], [12, 12]], $this->ensured, 'files whose ID or storage changed');
	}

	public function testAFolderMovedWithinAStorageTouchesNothing(): void {
		$listener = $this->listener();
		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')->willReturn('/alice/files/dossier');
		$listener->handle(new NodeRenamedEvent($folder, $this->createMock(Folder::class)));
		$this->assertSame([], $this->ensured);
	}
}
