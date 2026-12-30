<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Retention;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\ArchiefMeta\Db\DestructionDecision;
use OCA\ArchiefMeta\Db\DestructionDecisionMapper;
use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Retention\DeletionGuard;
use OCA\ArchiefMeta\Retention\DestructionClientFactory;
use OCA\ArchiefMeta\Retention\DestructionService;
use OCA\ArchiefMeta\Retention\RetentionLog;
use OCA\ArchiefMeta\Retention\StorageLockReader;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocation;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

class DestructionServiceTest extends TestCase {
	private const RECORD = '0b0c6a52-8f2b-4c7e-9a51-3b1c2d4e5f60';

	private FakeS3 $s3;
	/** @var array<string, array{mode?: string, until?: string, hold?: bool}> versions of urn:oid:42 by version ID */
	private array $versions = [];
	/** @var list<string> */
	private array $markers = [];
	/** @var list<array{0: string, 1: string, 2: array<string, mixed>, 3: bool}> */
	private array $logged = [];
	private ?DestructionDecision $stored = null;
	private File&MockObject $file;
	private DeletionGuard&MockObject $guard;

	protected function setUp(): void {
		$this->s3 = new FakeS3();
		$this->file = $this->createMock(File::class);
		$this->file->method('getPath')->willReturn('/alice/files/besluit.pdf');
		$storage = $this->createMock(IStorage::class);
		$storage->method('getId')->willReturn('object::store:amazon::archive');
		$this->file->method('getStorage')->willReturn($storage);
		$this->guard = $this->createMock(DeletionGuard::class);
	}

	private function service(bool $withClient = true, bool $linked = true): DestructionService {
		$client = $this->s3->client(function (string $op, array $args): array|string {
			$version = $this->versions[$args['VersionId'] ?? ''] ?? null;
			return match ($op) {
				'ListObjectVersions' => [
					'Versions' => array_map(static fn (string $id): array => ['Key' => 'urn:oid:42', 'VersionId' => $id], array_map('strval', array_keys($this->versions))),
					'DeleteMarkers' => array_map(static fn (string $id): array => ['Key' => 'urn:oid:42', 'VersionId' => $id], $this->markers),
				],
				'GetObjectRetention' => isset($version['until']) ? ['Retention' => ['Mode' => $version['mode'] ?? 'GOVERNANCE', 'RetainUntilDate' => $version['until']]] : 'NoSuchObjectLockConfiguration',
				'GetObjectLegalHold' => ['LegalHold' => ['Status' => ($version['hold'] ?? false) ? 'ON' : 'OFF']],
				'DeleteObject' => $this->deleteVersion((string)$args['VersionId']),
				default => 'AccessDenied',
			};
		});

		$mapper = $this->createMock(DestructionDecisionMapper::class);
		$mapper->method('insert')->willReturnCallback(fn (DestructionDecision $d): DestructionDecision => $this->stored = $d);
		$mapper->method('update')->willReturnCallback(fn (DestructionDecision $d): DestructionDecision => $this->stored = $d);
		$mapper->method('findByReference')->willReturnCallback(fn (string $ref): ?DestructionDecision => $this->stored?->getReference() === $ref ? $this->stored : null);

		$link = new RecordLink();
		$link->setRecordId(self::RECORD);
		$link->setFileId(42);
		$link->setState($linked ? RecordId::STATE_LINKED : RecordId::STATE_MISSING);
		$records = $this->createMock(RecordIdService::class);
		$records->method('resolve')->willReturn($link);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getFirstNodeById')->willReturn($this->file);
		$locator = $this->createMock(S3ObjectLocator::class);
		$locator->method('locate')->willReturn(new S3ObjectLocation($client, 'archive', 'urn:oid:42', true));
		$clients = $this->createMock(DestructionClientFactory::class);
		$clients->method('create')->willReturn($withClient ? $client : null);
		$log = $this->createMock(RetentionLog::class);
		$log->method('write')->willReturnCallback(function (string $event, string $message, array $context, bool $warning = false): void {
			$this->logged[] = [$event, $message, $context, $warning];
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturn(new DateTimeImmutable('2026-12-16T12:00:00Z'));
		$time->method('getTime')->willReturn(1797422400);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn(false);

		return new DestructionService($mapper, $records, $root, $locator, new StorageLockReader(), $clients, $this->guard, $log, $time, $container);
	}

	/** @return array<string, mixed> */
	private function deleteVersion(string $id): array {
		unset($this->versions[$id]);
		$this->markers = array_values(array_diff($this->markers, [$id]));
		return [];
	}

	private function register(DestructionService $service): void {
		$service->register('VB-2026-001', '2026-12-01', 'Gemeentesecretaris', [strtoupper(self::RECORD)], 'admin');
	}

	public function testRegisterStoresAndLogsTheDecision(): void {
		$service = $this->service();
		$this->register($service);
		$this->assertNotNull($this->stored);
		$this->assertSame([self::RECORD], $this->stored->recordIdList());
		$this->assertSame('2026-12-01', $this->stored->getDecidedOn());
		$this->assertSame('destruction-decision-registered', $this->logged[0][0]);
		$this->assertSame('VB-2026-001', $this->logged[0][2]['decision']);
		$this->assertSame([$this->stored], [$service->find('VB-2026-001')]);
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: list<string>}>
	 */
	public static function invalidDecisions(): array {
		return [
			'no reference' => ['', '2026-12-01', 'x', [self::RECORD]],
			'no decider' => ['R', '2026-12-01', ' ', [self::RECORD]],
			'bad date' => ['R', '01-12-2026', 'x', [self::RECORD]],
			'impossible date' => ['R', '2026-02-30', 'x', [self::RECORD]],
			'bad record id' => ['R', '2026-12-01', 'x', ['nope']],
			'no records' => ['R', '2026-12-01', 'x', []],
		];
	}

	/**
	 * @param list<string> $ids
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidDecisions')]
	public function testRegisterRefusesAnIncompleteDecision(string $reference, string $date, string $by, array $ids): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service()->register($reference, $date, $by, $ids, 'admin');
	}

	public function testRegisterRefusesADuplicateReference(): void {
		$service = $this->service();
		$this->register($service);
		$this->expectException(InvalidArgumentException::class);
		$this->register($service);
	}

	public function testExecuteDeletesEveryVersionWithBypass(): void {
		$this->versions = ['v1' => ['until' => '2031-03-01T00:00:00Z', 'mode' => 'GOVERNANCE'], 'v2' => []];
		$this->file->expects($this->once())->method('delete')->willReturnCallback(function (): void {
			$this->markers[] = 'm1';
		});
		$this->guard->expects($this->once())->method('allow')->with('archive', 'urn:oid:42');
		$this->guard->expects($this->once())->method('disallow')->with('archive', 'urn:oid:42');
		$service = $this->service();
		$this->register($service);

		$results = $service->execute('VB-2026-001', 'admin');
		$this->assertSame('destroyed', $results[0]['result']);
		$this->assertSame(3, $results[0]['versionsDeleted']);
		$this->assertSame([], $this->versions);
		$this->assertSame([], $this->markers);
		foreach ($this->s3->calls as [$name, $args]) {
			if ($name === 'DeleteObject') {
				$this->assertTrue($args['BypassGovernanceRetention']);
				$this->assertArrayHasKey('VersionId', $args);
			}
		}
		$this->assertNotNull($this->stored?->getExecutedAt());
		$last = end($this->logged);
		$this->assertSame('destruction-carried-out', $last[0]);
		$this->assertSame('VB-2026-001', $last[2]['decision']);
		$this->assertSame(self::RECORD, $last[2]['recordId']);
	}

	public function testComplianceIsRefusedAndNothingIsDeleted(): void {
		$this->versions = ['v1' => ['until' => '2031-03-01T00:00:00Z', 'mode' => 'COMPLIANCE']];
		$this->file->expects($this->never())->method('delete');
		$service = $this->service();
		$this->register($service);

		$results = $service->execute('VB-2026-001', 'admin');
		$this->assertSame('refused', $results[0]['result']);
		$this->assertSame('the object is in COMPLIANCE mode until 2031-03-01T00:00:00Z', $results[0]['reason']);
		$this->assertNotContains('DeleteObject', $this->s3->names());
		$last = end($this->logged);
		$this->assertSame('destruction-refused', $last[0]);
		$this->assertSame('2031-03-01T00:00:00Z', $last[2]['retainUntil']);
	}

	public function testLegalHoldIsRefused(): void {
		$this->versions = ['v1' => ['hold' => true]];
		$service = $this->service();
		$this->register($service);
		$results = $service->execute('VB-2026-001', 'admin');
		$this->assertSame('refused', $results[0]['result']);
		$this->assertSame('the object is under legal hold', $results[0]['reason']);
	}

	public function testRecordWithoutFileFails(): void {
		$service = $this->service(true, false);
		$this->register($service);
		$this->assertSame('failed', $service->execute('VB-2026-001', 'admin')[0]['result']);
	}

	public function testNoDestructionAccountIsAnError(): void {
		$service = $this->service(false);
		$this->register($service);
		$this->expectException(RuntimeException::class);
		$service->execute('VB-2026-001', 'admin');
	}

	public function testUnknownDecisionIsAnError(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service()->execute('nope', 'admin');
	}

	public function testFailedNextcloudDeleteLeavesTheStorageAlone(): void {
		$this->versions = ['v1' => []];
		$this->file->method('delete')->willThrowException(new RuntimeException('busy'));
		$service = $this->service();
		$this->register($service);
		$results = $service->execute('VB-2026-001', 'admin');
		$this->assertSame('failed', $results[0]['result']);
		$this->assertSame(['v1'], array_keys($this->versions));
	}
}
