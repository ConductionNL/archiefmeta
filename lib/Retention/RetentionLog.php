<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Retention;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes every refusal, registered destruction decision and destruction to the
 * Nextcloud log, and to the audit log when admin_audit is enabled (it listens for
 * CriticalActionPerformedEvent).
 */
class RetentionLog {
	public function __construct(
		private LoggerInterface $logger,
		private IEventDispatcher $dispatcher,
	) {
	}

	/**
	 * @param array<string, mixed> $context record id, path, storage, user, mode, retainUntil, legalHold, decision
	 */
	public function write(string $event, string $message, array $context, bool $warning = false): void {
		$context = ['app' => 'archiefmeta', 'event' => $event] + $context;
		$line = 'archiefmeta ' . $event . ': ' . $message . ' ' . json_encode(array_diff_key($context, ['app' => true]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($warning) {
			$this->logger->warning($line, $context);
		} else {
			$this->logger->info($line, $context);
		}
		try {
			$this->dispatcher->dispatchTyped(new CriticalActionPerformedEvent('%s', [$line]));
		} catch (Throwable $e) {
			$this->logger->debug('archiefmeta: audit log event failed: ' . $e->getMessage(), ['app' => 'archiefmeta']);
		}
	}
}
