<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Storage;

use OC\Files\Filesystem;
use OCA\ArchiefMeta\Retention\DeletionGuard;
use OCA\ArchiefMeta\Storage\StorageLockRegistration;
use OCA\ArchiefMeta\Storage\StorageLockWrapper;
use OCP\Files\ForbiddenException;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\TestCase;

class StorageLockWrapperTest extends TestCase {
	/** @var list<array{0: string, 1: string}> */
	private array $asked = [];

	private function guard(bool $refuse = false, bool $enabled = true): DeletionGuard {
		$guard = $this->createMock(DeletionGuard::class);
		$guard->method('enabled')->willReturn($enabled);
		$guard->method('assertDeletable')->willReturnCallback(function (object $storage, string $path, string $operation) use ($refuse): void {
			$this->asked[] = [$path, $operation];
			if ($refuse) {
				throw new ForbiddenException('locked', false);
			}
		});
		return $guard;
	}

	public function testDeleteIsCheckedThenPassedOn(): void {
		$inner = $this->createMock(IStorage::class);
		$inner->expects($this->once())->method('unlink')->with('a.pdf')->willReturn(true);
		$inner->expects($this->once())->method('rmdir')->with('dir')->willReturn(true);
		$wrapper = new StorageLockWrapper(['storage' => $inner, 'guard' => $this->guard()]);
		$this->assertTrue($wrapper->unlink('a.pdf'));
		$this->assertTrue($wrapper->rmdir('dir'));
		$this->assertSame([['a.pdf', 'delete'], ['dir', 'delete']], $this->asked);
	}

	public function testRefusalStopsTheDelete(): void {
		$inner = $this->createMock(IStorage::class);
		$inner->expects($this->never())->method('unlink');
		$wrapper = new StorageLockWrapper(['storage' => $inner, 'guard' => $this->guard(true)]);
		$this->expectException(ForbiddenException::class);
		$wrapper->unlink('a.pdf');
	}

	public function testRenameOnObjectStoreIsOnlyCheckedIntoTheTrash(): void {
		$inner = $this->createMock(IStorage::class);
		$inner->method('rename')->willReturn(true);
		$wrapper = new StorageLockWrapper(['storage' => $inner, 'guard' => $this->guard()]);
		$wrapper->rename('files/a.pdf', 'files/b.pdf');
		$wrapper->rename('files/a.pdf', 'files_trashbin/files/a.pdf.d1');
		$this->assertSame([['files/a.pdf', 'move-to-trash']], $this->asked);
	}

	public function testRenameOnPathKeyedMountIsChecked(): void {
		$inner = $this->createMock(IStorage::class);
		$inner->method('rename')->willReturn(true);
		$wrapper = new StorageLockWrapper(['storage' => $inner, 'guard' => $this->guard(), 'keyIsPath' => true]);
		$wrapper->rename('a.pdf', 'b.pdf');
		$this->assertSame([['a.pdf', 'rename']], $this->asked);
	}

	public function testMoveFromAnotherStorageChecksTheSource(): void {
		$wrapper = new StorageLockWrapper(['storage' => $this->createMock(IStorage::class), 'guard' => $this->guard()]);
		$wrapper->moveFromStorage($this->createMock(IStorage::class), 'a.pdf', 'files_trashbin/files/a.pdf.d1');
		$this->assertSame([['a.pdf', 'move-to-trash']], $this->asked);
	}

	public function testRegistrationWrapsOnlyS3Storages(): void {
		$registration = new StorageLockRegistration($this->guard());
		$plain = $this->createMock(IStorage::class);
		$this->assertSame($plain, $registration->wrap($plain));
		$this->assertNull(StorageLockRegistration::kind(new \stdClass()));
		$mount = new class {
			public function getConnection(): object {
				return new \stdClass();
			}

			public function getBucket(): string {
				return 'archive';
			}
		};
		$this->assertSame('path', StorageLockRegistration::kind($mount));
		$objectStore = new class {
			public function getObjectStore(): object {
				return new class {
					public function getConnection(): object {
						return new \stdClass();
					}
				};
			}

			public function getURN(int $id): string {
				return 'urn:oid:' . $id;
			}
		};
		$this->assertSame('object', StorageLockRegistration::kind($objectStore));
	}

	public function testRegistrationAddsTheWrapperOnlyWhenEnabled(): void {
		Filesystem::$wrappers = [];
		(new StorageLockRegistration($this->guard(false, false)))->register();
		$this->assertSame([], Filesystem::$wrappers);
		(new StorageLockRegistration($this->guard()))->register();
		[$callback, $priority] = Filesystem::$wrappers[StorageLockRegistration::WRAPPER];
		$this->assertSame(StorageLockRegistration::PRIORITY, $priority);
		$plain = $this->createMock(IStorage::class);
		$this->assertSame($plain, $callback('/alice/', $plain, $this->createMock(IMountPoint::class)));
	}
}
