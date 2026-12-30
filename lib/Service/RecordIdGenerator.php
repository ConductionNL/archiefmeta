<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Service;

use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Issues record IDs as UUID version 7 (RFC 9562): 48 bits of Unix time in
 * milliseconds followed by 74 random bits.
 *
 * Time ordered IDs keep the lookup table index compact, and the embedded time is
 * the moment the record was first seen, which is not confidential.
 */
class RecordIdGenerator {
	public function __construct(
		private ITimeFactory $timeFactory,
	) {
	}

	public function generate(): string {
		$milliseconds = (int)$this->timeFactory->now()->format('Uv');
		$bytes = substr(pack('J', $milliseconds), 2, 6) . random_bytes(10);
		$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
		$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
		$hex = bin2hex($bytes);
		return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
	}
}
