<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Retention;

use OCA\ArchiefMeta\Retention\RetentionLog;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RetentionLogTest extends TestCase {
	public function testWritesLogAndAuditEvent(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->callback(static fn (string $line): bool => str_starts_with($line, 'archiefmeta deletion-refused: locked {"event":"deletion-refused","recordId":"r1"')),
			$this->callback(static fn (array $context): bool => $context['app'] === 'archiefmeta' && $context['recordId'] === 'r1'),
		);
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())->method('dispatchTyped')->with($this->callback(
			static fn (CriticalActionPerformedEvent $event): bool => str_contains($event->getParameters()[0], '"recordId":"r1"'),
		));
		(new RetentionLog($logger, $dispatcher))->write('deletion-refused', 'locked', ['recordId' => 'r1'], true);
	}

	public function testInfoForNonWarnings(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info');
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willThrowException(new \RuntimeException('no audit'));
		(new RetentionLog($logger, $dispatcher))->write('destruction-carried-out', 'done', []);
	}
}
