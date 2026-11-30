<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Model;

use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Model\Source;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class RecordIdTest extends TestCase {
	public function testAcceptsCanonicalUuidsOnly(): void {
		$this->assertTrue(RecordId::isValid('019ad3f2-6a1b-7c3d-8e4f-0123456789ab'));
		$this->assertTrue(RecordId::isValid('f47ac10b-58cc-4372-a567-0e02b2c3d479'));
		$this->assertFalse(RecordId::isValid('019AD3F2-6A1B-7C3D-8E4F-0123456789AB'));
		$this->assertFalse(RecordId::isValid('42'));
		$this->assertFalse(RecordId::isValid('019ad3f2-6a1b-7c3d-ce4f-0123456789ab'));
	}

	public function testNormalisesCaseAndWhitespace(): void {
		$this->assertSame('019ad3f2-6a1b-7c3d-8e4f-0123456789ab', RecordId::normalise(' 019AD3F2-6A1B-7C3D-8E4F-0123456789AB '));
		$this->assertNull(RecordId::normalise('not-a-uuid'));
	}

	public function testRecordIdSourceIsNotTheStorageLayer(): void {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$this->assertFalse(Source::RecordId->isStorageLayer());
		$this->assertSame('Record ID issued by this Nextcloud', Source::RecordId->label($l));
	}
}
