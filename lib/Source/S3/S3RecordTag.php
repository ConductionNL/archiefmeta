<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Source\S3;

use Aws\Exception\AwsException;
use OCA\ArchiefMeta\Model\RecordId;
use RuntimeException;

/**
 * Reads and writes the record ID tag on the current version of an S3 object.
 *
 * Tags are used rather than object metadata because PutObjectTagging changes the
 * tags of an existing version in place. Changing metadata means copying the object,
 * which creates a new version and, under Object Lock, a new retention date.
 *
 * PutObjectTagging replaces the whole tag set, so the other tags are read first
 * and written back unchanged.
 */
class S3RecordTag {
	/** S3 allows at most this many tags on one object version. */
	public const MAX_TAGS = 10;

	private const ABSENT_ERRORS = ['NoSuchKey', 'NotFound', 'NoSuchVersion', 'NoSuchTagSet'];

	/**
	 * The record ID on the current version, or null when it has none.
	 *
	 * @throws RuntimeException when the object or its tags cannot be read
	 */
	public function read(S3ObjectLocation $location): ?string {
		$tags = $this->tags($location, null);
		if ($tags === null) {
			return null;
		}
		return RecordId::normalise($tags[RecordId::TAG_KEY] ?? '');
	}

	/**
	 * Puts the record ID on the current version of the object, keeping its other tags.
	 *
	 * The version is pinned with HeadObject first, so a concurrent upload never gets
	 * a tag set read from another version. Its own write event tags that one.
	 *
	 * @throws RuntimeException when the tag cannot be written
	 */
	public function write(S3ObjectLocation $location, string $recordId): void {
		$versionId = $this->currentVersion($location);
		$tags = $this->tags($location, $versionId);
		if ($tags === null) {
			throw new RuntimeException('The object ' . $location->key . ' does not exist');
		}
		if (($tags[RecordId::TAG_KEY] ?? null) === $recordId) {
			return;
		}
		$tags[RecordId::TAG_KEY] = $recordId;
		if (count($tags) > self::MAX_TAGS) {
			throw new RuntimeException('The object ' . $location->key . ' already has ' . self::MAX_TAGS . ' tags');
		}

		$tagSet = [];
		foreach ($tags as $key => $value) {
			$tagSet[] = ['Key' => $key, 'Value' => $value];
		}
		$this->run(fn () => $location->client->putObjectTagging($this->args($location, $versionId) + ['Tagging' => ['TagSet' => $tagSet]]));
	}

	private function currentVersion(S3ObjectLocation $location): ?string {
		$result = $this->run(fn () => $location->client->headObject($this->args($location, null)));
		$versionId = $result['VersionId'] ?? null;
		return is_string($versionId) && $versionId !== '' && $versionId !== 'null' ? $versionId : null;
	}

	/**
	 * @return array<string, string>|null the tags by key as stored, or null when the object does not exist
	 */
	private function tags(S3ObjectLocation $location, ?string $versionId): ?array {
		try {
			$result = $location->client->getObjectTagging($this->args($location, $versionId));
		} catch (AwsException $e) {
			if (in_array($e->getAwsErrorCode(), self::ABSENT_ERRORS, true)) {
				return null;
			}
			throw new RuntimeException('GetObjectTagging failed for ' . $location->key . ': ' . $e->getAwsErrorCode(), 0, $e);
		}
		$tags = [];
		foreach ((array)($result['TagSet'] ?? []) as $tag) {
			if (is_array($tag) && isset($tag['Key'], $tag['Value'])) {
				$tags[(string)$tag['Key']] = (string)$tag['Value'];
			}
		}
		return $tags;
	}

	/**
	 * @return array{Bucket: string, Key: string, VersionId?: string}
	 */
	private function args(S3ObjectLocation $location, ?string $versionId): array {
		$args = ['Bucket' => $location->bucket, 'Key' => $location->key];
		if ($versionId !== null) {
			$args['VersionId'] = $versionId;
		}
		return $args;
	}

	/**
	 * @template T
	 * @param callable(): T $request
	 * @return T
	 */
	private function run(callable $request): mixed {
		try {
			return $request();
		} catch (AwsException $e) {
			throw new RuntimeException('S3 request failed: ' . ($e->getAwsErrorCode() ?? $e->getMessage()), 0, $e);
		}
	}
}
