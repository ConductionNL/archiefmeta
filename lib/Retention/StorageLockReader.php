<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Retention;

use Aws\Exception\AwsException;
use Aws\S3\S3ClientInterface;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * Reads the Object Lock retention and legal hold of one S3 object version.
 *
 * An object or bucket without a lock answers with an error code that means
 * "no such setting"; that reads as no lock. Any other failure is reported to the
 * caller, so a deletion is never allowed because a lookup failed silently.
 */
class StorageLockReader {
	/** S3 error codes that mean "this object or bucket has no such setting". */
	private const ABSENT_ERRORS = [
		'NoSuchObjectLockConfiguration',
		'ObjectLockConfigurationNotFoundError',
		'NoSuchKey',
		'NoSuchVersion',
		'InvalidRequest',
		'MethodNotAllowed',
	];

	/**
	 * @throws StorageLockUnreadable when the storage could not be asked
	 */
	public function read(S3ClientInterface $client, string $bucket, string $key, ?string $versionId = null): ?StorageLock {
		$args = ['Bucket' => $bucket, 'Key' => $key];
		if ($versionId !== null) {
			$args['VersionId'] = $versionId;
		}
		$retention = $this->call(static fn () => $client->getObjectRetention($args)['Retention'] ?? null);
		$legalHold = $this->call(static fn () => $client->getObjectLegalHold($args)['LegalHold']['Status'] ?? null);

		$mode = is_array($retention) ? strtoupper((string)($retention['Mode'] ?? '')) : '';
		$until = is_array($retention) ? $this->toUtc($retention['RetainUntilDate'] ?? null) : null;
		$hold = is_string($legalHold) && strtoupper($legalHold) === 'ON';
		if ($until === null && !$hold) {
			return null;
		}
		return new StorageLock($mode, $until, $hold, $versionId);
	}

	private function call(callable $call): mixed {
		try {
			return $call();
		} catch (AwsException $e) {
			if (in_array($e->getAwsErrorCode(), self::ABSENT_ERRORS, true) || $e->getStatusCode() === 404) {
				return null;
			}
			throw new StorageLockUnreadable($e->getAwsErrorCode() ?? $e->getMessage(), 0, $e);
		} catch (Throwable $e) {
			throw new StorageLockUnreadable($e->getMessage(), 0, $e);
		}
	}

	private function toUtc(mixed $value): ?DateTimeImmutable {
		try {
			if ($value instanceof DateTimeInterface) {
				return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
			}
			if (is_string($value) && $value !== '') {
				return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
			}
		} catch (Throwable) {
		}
		return null;
	}
}
