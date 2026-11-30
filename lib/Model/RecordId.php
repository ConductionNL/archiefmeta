<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Model;

/**
 * Names shared by everything that handles the durable record ID.
 */
final class RecordId {
	/** The S3 object tag that carries the record ID with the object. */
	public const TAG_KEY = 'archiefmeta-record-id';

	/** Where the ID lives: on the S3 object as a tag, or only inside Nextcloud. */
	public const CARRIER_S3_TAG = 's3-object-tag';
	public const CARRIER_NEXTCLOUD = 'nextcloud';

	/** Whether the current version of the S3 object carries the tag. */
	public const TAG_OK = 'ok';
	public const TAG_FAILED = 'failed';
	public const TAG_NONE = 'none';

	/** Whether the record resolves to a file. */
	public const STATE_LINKED = 'linked';
	public const STATE_MISSING = 'missing';

	private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

	private function __construct() {
	}

	/**
	 * Whether a string is a UUID in canonical lower case form.
	 */
	public static function isValid(string $value): bool {
		return preg_match(self::PATTERN, $value) === 1;
	}

	/**
	 * Lower cases and trims a UUID, or returns null when it is not one.
	 */
	public static function normalise(string $value): ?string {
		$value = strtolower(trim($value));
		return self::isValid($value) ? $value : null;
	}
}
