<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Source\S3;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\Create;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocation;
use OCA\ArchiefMeta\Source\S3\S3RecordTag;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class S3RecordTagTest extends TestCase {
	private const ID = '019ad3f2-6a1b-7c3d-8e4f-0123456789ab';

	/** @var list<array{0: string, 1: array<string, mixed>}> */
	private array $calls = [];

	/**
	 * An S3 client whose transport answers from $responses by operation name.
	 * A string answer is thrown as an S3 error with that code.
	 *
	 * @param array<string, array<string, mixed>|string> $responses
	 */
	private function location(array $responses): S3ObjectLocation {
		$client = new S3Client([
			'region' => 'us-east-1',
			'version' => 'latest',
			'credentials' => ['key' => 'k', 'secret' => 's'],
			'handler' => function (CommandInterface $command) use ($responses) {
				$this->calls[] = [$command->getName(), $command->toArray()];
				$answer = $responses[$command->getName()] ?? 'NoSuchKey';
				if (is_string($answer)) {
					return Create::rejectionFor(new S3Exception('error', $command, ['code' => $answer]));
				}
				return Create::promiseFor(new Result($answer));
			},
		]);
		return new S3ObjectLocation($client, 'external', 'folderG/g1.txt');
	}

	/**
	 * @return list<array{Key: string, Value: string}>|null
	 */
	private function writtenTagSet(): ?array {
		foreach ($this->calls as [$name, $args]) {
			if ($name === 'PutObjectTagging') {
				return $args['Tagging']['TagSet'];
			}
		}
		return null;
	}

	public function testReadsTheRecordIdTag(): void {
		$tag = new S3RecordTag();

		$this->assertSame(self::ID, $tag->read($this->location(['GetObjectTagging' => ['TagSet' => [['Key' => 'archiefmeta-record-id', 'Value' => strtoupper(self::ID)]]]])));
		$this->assertNull($tag->read($this->location(['GetObjectTagging' => ['TagSet' => [['Key' => 'mdto-classificatie', 'Value' => 'Openbaar']]]])));
		$this->assertNull($tag->read($this->location(['GetObjectTagging' => ['TagSet' => [['Key' => 'archiefmeta-record-id', 'Value' => 'garbage']]]])));
		$this->assertNull($tag->read($this->location(['GetObjectTagging' => 'NoSuchKey'])));
	}

	public function testReadFailureThrows(): void {
		$this->expectException(RuntimeException::class);
		(new S3RecordTag())->read($this->location(['GetObjectTagging' => 'AccessDenied']));
	}

	public function testWriteKeepsOtherTagsAndPinsTheCurrentVersion(): void {
		(new S3RecordTag())->write($this->location([
			'HeadObject' => ['VersionId' => 'v2'],
			'GetObjectTagging' => ['TagSet' => [['Key' => 'mdto-classificatie', 'Value' => 'Openbaar']]],
			'PutObjectTagging' => [],
		]), self::ID);

		$this->assertSame(['HeadObject', 'GetObjectTagging', 'PutObjectTagging'], array_column($this->calls, 0));
		$this->assertSame('v2', $this->calls[1][1]['VersionId']);
		$this->assertSame('v2', $this->calls[2][1]['VersionId']);
		$this->assertSame([
			['Key' => 'mdto-classificatie', 'Value' => 'Openbaar'],
			['Key' => 'archiefmeta-record-id', 'Value' => self::ID],
		], $this->writtenTagSet());
	}

	public function testWriteOverwritesACopiedRecordIdAndSkipsWhenAlreadyRight(): void {
		(new S3RecordTag())->write($this->location([
			'HeadObject' => ['VersionId' => 'null'],
			'GetObjectTagging' => ['TagSet' => [['Key' => 'archiefmeta-record-id', 'Value' => '019ad3f2-0000-7000-8000-000000000000']]],
			'PutObjectTagging' => [],
		]), self::ID);
		$this->assertArrayNotHasKey('VersionId', $this->calls[2][1]);
		$this->assertSame([['Key' => 'archiefmeta-record-id', 'Value' => self::ID]], $this->writtenTagSet());

		$this->calls = [];
		(new S3RecordTag())->write($this->location([
			'HeadObject' => [],
			'GetObjectTagging' => ['TagSet' => [['Key' => 'archiefmeta-record-id', 'Value' => self::ID]]],
		]), self::ID);
		$this->assertNull($this->writtenTagSet());
	}

	public function testWriteRefusesAnEleventhTag(): void {
		$tagSet = [];
		for ($i = 1; $i <= 10; $i++) {
			$tagSet[] = ['Key' => 'tag-' . $i, 'Value' => 'x'];
		}
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('already has 10 tags');

		(new S3RecordTag())->write($this->location(['HeadObject' => [], 'GetObjectTagging' => ['TagSet' => $tagSet]]), self::ID);
	}

	public function testWriteFailuresThrow(): void {
		$this->expectException(RuntimeException::class);
		(new S3RecordTag())->write($this->location(['HeadObject' => [], 'GetObjectTagging' => ['TagSet' => []], 'PutObjectTagging' => 'AccessDenied']), self::ID);
	}

	public function testWriteToAMissingObjectThrows(): void {
		$this->expectException(RuntimeException::class);
		(new S3RecordTag())->write($this->location(['HeadObject' => [], 'GetObjectTagging' => 'NoSuchKey']), self::ID);
	}
}
