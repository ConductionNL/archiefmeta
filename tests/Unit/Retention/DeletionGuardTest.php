<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Retention;

use DateTimeImmutable;
use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Db\RecordLinkMapper;
use OCA\ArchiefMeta\Retention\DeletionGuard;
use OCA\ArchiefMeta\Retention\RetentionLog;
use OCA\ArchiefMeta\Retention\StorageLockReader;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocation;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\ForbiddenException;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DeletionGuardTest extends TestCase {
	private FakeS3 $s3;
	/** @var array<string, array{mode?: string, until?: string, hold?: bool, denied?: bool}> lock per key */
	private array $locks = [];
	/** @var list<array{0: string, 1: string, 2: array<string, mixed>, 3: bool}> */
	private array $logged = [];
	private RetentionLog&MockObject $log;

	protected function setUp(): void {
		$this->s3 = new FakeS3();
		$this->log = $this->createMock(RetentionLog::class);
		$this->log->method('write')->willReturnCallback(function (string $event, string $message, array $context, bool $warning = false): void {
			$this->logged[] = [$event, $message, $context, $warning];
		});
	}

	private function guard(bool $enabled = true): DeletionGuard {
		$client = $this->s3->client(function (string $op, array $args): array|string {
			$lock = $this->locks[$args['Key']] ?? null;
			if ($lock['denied'] ?? false) {
				return 'AccessDenied';
			}
			if ($op === 'GetObjectRetention') {
				return isset($lock['until']) ? ['Retention' => ['Mode' => $lock['mode'] ?? 'GOVERNANCE', 'RetainUntilDate' => $lock['until']]] : 'NoSuchObjectLockConfiguration';
			}
			if ($op === 'GetObjectLegalHold') {
				return ['LegalHold' => ['Status' => ($lock['hold'] ?? false) ? 'ON' : 'OFF']];
			}
			return 'AccessDenied';
		});
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueBool')->willReturn($enabled);
		$locator = $this->createMock(S3ObjectLocator::class);
		$locator->method('locateIn')->willReturnCallback(static fn (mixed $storage, string $path, int $id): S3ObjectLocation => new S3ObjectLocation($client, 'archive', 'urn:oid:' . $id, true));
		$records = $this->createMock(RecordLinkMapper::class);
		$records->method('findByFileId')->willReturnCallback(static function (int $id): RecordLink {
			$link = new RecordLink();
			$link->setRecordId('rec-' . $id);
			return $link;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturn(new DateTimeImmutable('2026-12-16T12:00:00Z'));
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $p = []): string => vsprintf($text, $p));
		$l->method('l')->willReturnCallback(static fn (string $type, int $ts): string => gmdate('j F Y', $ts));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		return new DeletionGuard($config, $locator, new StorageLockReader(), $records, $this->log, $time, $session, $factory);
	}

	private function entry(int $id, string $path, bool $folder = false): ICacheEntry {
		$entry = $this->createMock(ICacheEntry::class);
		$entry->method('getId')->willReturn($id);
		$entry->method('getPath')->willReturn($path);
		$entry->method('getMimeType')->willReturn($folder ? 'httpd/unix-directory' : 'application/pdf');
		return $entry;
	}

	/**
	 * A folder "archive" (id 10) holding a.pdf (11) and sub/b.pdf (13).
	 */
	private function storage(): object {
		$entries = [
			'archive' => $this->entry(10, 'archive', true),
			'archive/a.pdf' => $this->entry(11, 'archive/a.pdf'),
			'archive/sub' => $this->entry(12, 'archive/sub', true),
			'archive/sub/b.pdf' => $this->entry(13, 'archive/sub/b.pdf'),
		];
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static fn (string $path): ICacheEntry|false => $entries[$path] ?? false);
		$cache->method('getFolderContentsById')->willReturnCallback(static fn (int $id): array => match ($id) {
			10 => [$entries['archive/a.pdf'], $entries['archive/sub']],
			12 => [$entries['archive/sub/b.pdf']],
			default => [],
		});
		return new class($cache) {
			public function __construct(
				private ICache $cache,
			) {
			}

			public function getCache(): ICache {
				return $this->cache;
			}

			public function getId(): string {
				return 'object::store:amazon::archive';
			}
		};
	}

	public function testDisabledGuardAsksNothing(): void {
		$this->locks['urn:oid:11'] = ['until' => '2031-03-01T00:00:00Z'];
		$this->guard(false)->assertDeletable($this->storage(), 'archive/a.pdf', 'delete');
		$this->assertSame([], $this->s3->calls);
	}

	public function testUnlockedFileMayBeDeleted(): void {
		$this->guard()->assertDeletable($this->storage(), 'archive/a.pdf', 'delete');
		$this->assertSame(['GetObjectRetention', 'GetObjectLegalHold'], $this->s3->names());
		$this->assertSame([], $this->logged);
	}

	public function testExpiredRetentionMayBeDeleted(): void {
		$this->locks['urn:oid:11'] = ['until' => '2020-01-01T00:00:00Z'];
		$this->guard()->assertDeletable($this->storage(), 'archive/a.pdf', 'delete');
		$this->assertSame([], $this->logged);
	}

	public function testLockedFileIsRefusedWithDateAndLogged(): void {
		$this->locks['urn:oid:11'] = ['until' => '2031-03-01T00:00:00Z', 'mode' => 'COMPLIANCE'];
		try {
			$this->guard()->assertDeletable($this->storage(), 'archive/a.pdf', 'delete');
			$this->fail('expected a refusal');
		} catch (ForbiddenException $e) {
			$this->assertSame('a.pdf is protected by the storage until 1 March 2031 and cannot be deleted', $e->getMessage());
		}
		[$event, , $context, $warning] = $this->logged[0];
		$this->assertSame('deletion-refused', $event);
		$this->assertTrue($warning);
		$this->assertSame('rec-11', $context['recordId']);
		$this->assertSame('archive/a.pdf', $context['path']);
		$this->assertSame('alice', $context['user']);
		$this->assertSame('COMPLIANCE', $context['mode']);
		$this->assertSame('2031-03-01T00:00:00Z', $context['retainUntil']);
		$this->assertSame('object::store:amazon::archive', $context['storage']);
	}

	public function testLegalHoldIsRefused(): void {
		$this->locks['urn:oid:11'] = ['hold' => true];
		$this->expectException(ForbiddenException::class);
		$this->expectExceptionMessage('a.pdf is under legal hold and cannot be deleted');
		$this->guard()->assertDeletable($this->storage(), 'archive/a.pdf', 'move-to-trash');
	}

	public function testFolderIsRefusedWhenAnyObjectInItIsLocked(): void {
		$this->locks['urn:oid:13'] = ['until' => '2031-03-01T00:00:00Z'];
		try {
			$this->guard()->assertDeletable($this->storage(), 'archive', 'delete');
			$this->fail('expected a refusal');
		} catch (ForbiddenException $e) {
			$this->assertStringStartsWith('b.pdf is protected by the storage until', $e->getMessage());
		}
		$this->assertSame('archive', $this->logged[0][2]['requestedPath']);
		$this->assertSame('archive/sub/b.pdf', $this->logged[0][2]['path']);
	}

	public function testAllowedObjectIsSkipped(): void {
		$this->locks['urn:oid:11'] = ['until' => '2031-03-01T00:00:00Z'];
		$guard = $this->guard();
		$guard->allow('archive', 'urn:oid:11');
		$guard->assertDeletable($this->storage(), 'archive/a.pdf', 'delete');
		$guard->disallow('archive', 'urn:oid:11');
		$this->expectException(ForbiddenException::class);
		$guard->assertDeletable($this->storage(), 'archive/a.pdf', 'delete');
	}

	public function testUnreadableLockIsRefused(): void {
		$this->locks['urn:oid:11'] = ['denied' => true];
		try {
			$this->guard()->assertDeletable($this->storage(), 'archive/a.pdf', 'delete');
			$this->fail('expected a refusal');
		} catch (ForbiddenException $e) {
			$this->assertStringContainsString('could not be asked whether it is locked', $e->getMessage());
		}
		$this->assertSame('AccessDenied', $this->logged[0][2]['error']);
	}

	public function testUnparsableDateReadsAsNoRetention(): void {
		$this->locks['urn:oid:11'] = ['until' => 'not a date'];
		$this->guard()->assertDeletable($this->storage(), 'archive/a.pdf', 'delete');
		$this->assertSame([], $this->logged);
	}

	public function testUnknownPathIsLeftToTheStorage(): void {
		$this->guard()->assertDeletable($this->storage(), 'nowhere', 'delete');
		$this->assertSame([], $this->s3->calls);
	}
}
