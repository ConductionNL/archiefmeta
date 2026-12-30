<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Service\RecordIdGenerator;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

class RecordIdGeneratorTest extends TestCase {
	private function generator(string $at): RecordIdGenerator {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturn(new DateTimeImmutable($at));
		return new RecordIdGenerator($time);
	}

	public function testIssuesVersion7UuidsWithTheTimeInFront(): void {
		$id = $this->generator('2026-11-30T12:00:00.123+00:00')->generate();

		$this->assertTrue(RecordId::isValid($id));
		$this->assertSame('7', $id[14]);
		$this->assertContains($id[19], ['8', '9', 'a', 'b']);
		$milliseconds = hexdec(str_replace('-', '', substr($id, 0, 13)));
		$this->assertSame((int)(new DateTimeImmutable('2026-11-30T12:00:00.123+00:00'))->format('Uv'), $milliseconds);
	}

	public function testIdsAreUniqueAndSortByTime(): void {
		$early = $this->generator('2026-11-30T12:00:00+00:00');
		$late = $this->generator('2026-11-30T12:00:01+00:00');

		$ids = [];
		for ($i = 0; $i < 100; $i++) {
			$ids[] = $early->generate();
		}
		$this->assertCount(100, array_unique($ids));
		$this->assertGreaterThan($ids[0], $late->generate());
	}
}
