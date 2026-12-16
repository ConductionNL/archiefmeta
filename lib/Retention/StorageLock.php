<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Retention;

use DateTimeImmutable;

/**
 * The lock the storage itself holds on one object version: S3 Object Lock
 * retention (mode and retain-until date) and legal hold.
 */
final class StorageLock {
	public const MODE_GOVERNANCE = 'GOVERNANCE';
	public const MODE_COMPLIANCE = 'COMPLIANCE';

	public function __construct(
		public readonly string $mode = '',
		public readonly ?DateTimeImmutable $retainUntil = null,
		public readonly bool $legalHold = false,
		public readonly ?string $versionId = null,
	) {
	}

	/** Whether the storage refuses to delete this version at the given moment. */
	public function protects(DateTimeImmutable $now): bool {
		return $this->legalHold || ($this->retainUntil !== null && $this->retainUntil > $now);
	}

	/** Whether an account with the bypass right can still delete this version. */
	public function bypassable(DateTimeImmutable $now): bool {
		if ($this->legalHold) {
			return false;
		}
		if ($this->retainUntil === null || $this->retainUntil <= $now) {
			return true;
		}
		return strtoupper($this->mode) !== self::MODE_COMPLIANCE;
	}

	public function retainUntilText(): string {
		return $this->retainUntil?->format('Y-m-d\TH:i:s\Z') ?? '';
	}

	/**
	 * @return array<string, string|bool|null>
	 */
	public function toLog(): array {
		return [
			'mode' => $this->mode !== '' ? $this->mode : null,
			'retainUntil' => $this->retainUntil?->format('Y-m-d\TH:i:s\Z'),
			'legalHold' => $this->legalHold,
			'versionId' => $this->versionId,
		];
	}
}
