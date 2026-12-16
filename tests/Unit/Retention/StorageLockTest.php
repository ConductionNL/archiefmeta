<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Retention;

use DateTimeImmutable;
use OCA\ArchiefMeta\Retention\StorageLock;
use PHPUnit\Framework\TestCase;

class StorageLockTest extends TestCase {
	private DateTimeImmutable $now;

	protected function setUp(): void {
		$this->now = new DateTimeImmutable('2026-12-16T12:00:00Z');
	}

	public function testFutureRetentionProtects(): void {
		$lock = new StorageLock('GOVERNANCE', new DateTimeImmutable('2031-03-01T00:00:00Z'));
		$this->assertTrue($lock->protects($this->now));
		$this->assertTrue($lock->bypassable($this->now));
		$this->assertSame('2031-03-01T00:00:00Z', $lock->retainUntilText());
	}

	public function testExpiredRetentionDoesNotProtect(): void {
		$lock = new StorageLock('COMPLIANCE', new DateTimeImmutable('2020-01-01T00:00:00Z'));
		$this->assertFalse($lock->protects($this->now));
		$this->assertTrue($lock->bypassable($this->now));
	}

	public function testComplianceIsNotBypassable(): void {
		$lock = new StorageLock('COMPLIANCE', new DateTimeImmutable('2031-03-01T00:00:00Z'));
		$this->assertTrue($lock->protects($this->now));
		$this->assertFalse($lock->bypassable($this->now));
	}

	public function testLegalHoldProtectsAndIsNotBypassable(): void {
		$lock = new StorageLock('', null, true, 'v1');
		$this->assertTrue($lock->protects($this->now));
		$this->assertFalse($lock->bypassable($this->now));
		$this->assertSame(['mode' => null, 'retainUntil' => null, 'legalHold' => true, 'versionId' => 'v1'], $lock->toLog());
	}
}
