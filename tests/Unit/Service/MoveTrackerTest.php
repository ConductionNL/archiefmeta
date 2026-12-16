<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Service;

use OCA\ArchiefMeta\Service\MoveTracker;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\TestCase;

class MoveTrackerTest extends TestCase {
	private function file(int $id, string $name): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getName')->willReturn($name);
		$file->method('getPath')->willReturn('/alice/files/' . $name);
		return $file;
	}

	/** @param list<File|Folder> $children */
	private function folder(string $name, array $children, string $path = ''): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getName')->willReturn($name);
		$folder->method('getPath')->willReturn($path !== '' ? $path : '/alice/files/' . $name);
		$folder->method('getDirectoryListing')->willReturn($children);
		return $folder;
	}

	public function testRemembersAFile(): void {
		$tracker = new MoveTracker();
		$tracker->remember($this->file(11, 'a.pdf'));
		$this->assertSame(['' => [11, '']], $tracker->take('/alice/files/a.pdf'));
		$this->assertSame([], $tracker->take('/alice/files/a.pdf'), 'taken once');
	}

	public function testRemembersEveryFileUnderAFolder(): void {
		$tracker = new MoveTracker();
		$tracker->remember($this->folder('dossier', [
			$this->file(11, 'a.pdf'),
			$this->folder('sub', [$this->file(13, 'b.pdf')]),
		]));
		$this->assertSame(['a.pdf' => [11, ''], 'sub/b.pdf' => [13, '']], $tracker->take('/alice/files/dossier'));
	}

	public function testRecordsTheMountPoint(): void {
		$mount = $this->createMock(\OCP\Files\Mount\IMountPoint::class);
		$mount->method('getMountPoint')->willReturn('/alice/files/archive/');
		$file = $this->file(11, 'a.pdf');
		$file->method('getMountPoint')->willReturn($mount);
		$this->assertSame('/alice/files/archive/', MoveTracker::mountOf($file));
	}

	public function testUnknownSourceGivesNothing(): void {
		$this->assertSame([], (new MoveTracker())->take('/nowhere'));
	}
}
