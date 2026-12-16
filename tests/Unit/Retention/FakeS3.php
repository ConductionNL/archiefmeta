<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Retention;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\Create;

/**
 * A real S3 client whose transport answers from a callback, recording every call.
 */
final class FakeS3 {
	/** @var list<array{0: string, 1: array<string, mixed>}> */
	public array $calls = [];

	/**
	 * @param callable(string, array<string, mixed>): (array<string, mixed>|string) $answer
	 *                                                                                      a string answer is thrown as an S3 error with that code
	 */
	public function client(callable $answer): S3Client {
		return new S3Client([
			'region' => 'us-east-1',
			'version' => 'latest',
			'credentials' => ['key' => 'k', 'secret' => 's'],
			'handler' => function (CommandInterface $command) use ($answer) {
				$args = $command->toArray();
				$this->calls[] = [$command->getName(), $args];
				$result = $answer($command->getName(), $args);
				if (is_string($result)) {
					return Create::rejectionFor(new S3Exception('error', $command, ['code' => $result]));
				}
				return Create::promiseFor(new Result($result));
			},
		]);
	}

	/** @return list<string> */
	public function names(): array {
		return array_map(static fn (array $call): string => $call[0], $this->calls);
	}
}
