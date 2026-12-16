<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Retention;

use OCA\ArchiefMeta\Retention\StorageLockReader;
use OCA\ArchiefMeta\Retention\StorageLockUnreadable;
use PHPUnit\Framework\TestCase;

class StorageLockReaderTest extends TestCase {
	public function testReadsRetentionAndLegalHold(): void {
		$s3 = new FakeS3();
		$client = $s3->client(static fn (string $op): array => match ($op) {
			'GetObjectRetention' => ['Retention' => ['Mode' => 'GOVERNANCE', 'RetainUntilDate' => '2031-03-01T00:00:00Z']],
			'GetObjectLegalHold' => ['LegalHold' => ['Status' => 'OFF']],
		});
		$lock = (new StorageLockReader())->read($client, 'archive', 'urn:oid:42');
		$this->assertNotNull($lock);
		$this->assertSame('GOVERNANCE', $lock->mode);
		$this->assertSame('2031-03-01T00:00:00Z', $lock->retainUntilText());
		$this->assertFalse($lock->legalHold);
	}

	public function testLegalHoldOnly(): void {
		$s3 = new FakeS3();
		$client = $s3->client(static fn (string $op): array|string => $op === 'GetObjectLegalHold' ? ['LegalHold' => ['Status' => 'ON']] : 'NoSuchObjectLockConfiguration');
		$lock = (new StorageLockReader())->read($client, 'archive', 'k', 'v7');
		$this->assertNotNull($lock);
		$this->assertTrue($lock->legalHold);
		$this->assertNull($lock->retainUntil);
		$this->assertSame('v7', $s3->calls[0][1]['VersionId']);
	}

	public function testNoLockReadsAsNull(): void {
		$client = (new FakeS3())->client(static fn (): string => 'ObjectLockConfigurationNotFoundError');
		$this->assertNull((new StorageLockReader())->read($client, 'archive', 'k'));
	}

	public function testOtherErrorIsReported(): void {
		$client = (new FakeS3())->client(static fn (): string => 'AccessDenied');
		$this->expectException(StorageLockUnreadable::class);
		(new StorageLockReader())->read($client, 'archive', 'k');
	}
}
