<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Service;

use Aws\S3\S3ClientInterface;
use DateTimeImmutable;
use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Db\RecordLinkMapper;
use OCA\ArchiefMeta\Model\Field;
use OCA\ArchiefMeta\Model\FieldValue;
use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Model\Source;
use OCA\ArchiefMeta\Service\RecordIdGenerator;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocation;
use OCA\ArchiefMeta\Source\S3\S3ObjectLocator;
use OCA\ArchiefMeta\Source\S3\S3RecordTag;
use OCA\ArchiefMeta\Storage\IMetadataStore;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/** The lookup table and file cache in memory. */
class InMemoryRecordLinks extends RecordLinkMapper {
	/** @var array<int, RecordLink> by row ID */
	public array $rows = [];
	/** @var array<int, array{storage: int, path: string}> file cache by file ID */
	public array $fileCache = [];
	/** A row another request inserts just before this one does. */
	public ?RecordLink $concurrentRow = null;
	private int $nextId = 1;

	public function findByRecordId(string $recordId): ?RecordLink {
		foreach ($this->rows as $row) {
			if ($row->getRecordId() === $recordId) {
				return $row;
			}
		}
		return null;
	}

	public function findByFileId(int $fileId): ?RecordLink {
		foreach ($this->rows as $row) {
			if ($row->getFileId() === $fileId) {
				return $row;
			}
		}
		return null;
	}

	public function fileExists(int $fileId): bool {
		return isset($this->fileCache[$fileId]);
	}

	public function fileIdAt(int $storageId, string $path): ?int {
		foreach ($this->fileCache as $fileId => $where) {
			if ($where === ['storage' => $storageId, 'path' => $path]) {
				return $fileId;
			}
		}
		return null;
	}

	public function locationOf(int $fileId): ?array {
		return $this->fileCache[$fileId] ?? null;
	}

	public function insert(Entity $entity): Entity {
		if ($this->concurrentRow !== null) {
			$row = $this->concurrentRow;
			$this->concurrentRow = null;
			$this->insert($row);
			throw new class('duplicate') extends DbException {
				public function getReason(): ?int {
					return self::REASON_UNIQUE_CONSTRAINT_VIOLATION;
				}
			};
		}
		$entity->setId($this->nextId++);
		$this->rows[$entity->getId()] = $entity;
		return $entity;
	}

	public function update(Entity $entity): Entity {
		$this->rows[$entity->getId()] = $entity;
		return $entity;
	}
}

class RecordIdServiceTest extends TestCase {
	private const A = '019ad3f2-6a1b-7c3d-8e4f-00000000000a';
	private const B = '019ad3f2-6a1b-7c3d-8e4f-00000000000b';
	private const C = '019ad3f2-6a1b-7c3d-8e4f-00000000000c';

	private InMemoryRecordLinks $links;
	/** @var array<string, string> record ID tag by object key */
	private array $tags = [];
	/** @var array<string, true> object keys whose tag cannot be written */
	private array $tagWriteFails = [];
	/** @var list<array{0: int, 1: FieldValue}> */
	private array $saved = [];
	/** @var list<string> */
	private array $minted = [self::A, self::B, self::C];
	private ?object $externalStorage = null;
	/** @var array<int, File> */
	private array $nodesById = [];

	protected function setUp(): void {
		$this->links = new InMemoryRecordLinks($this->createMock(IDBConnection::class));
	}

	private function service(string $bron = ''): RecordIdService {
		$generator = $this->createMock(RecordIdGenerator::class);
		$generator->method('generate')->willReturnCallback(fn (): string => array_shift($this->minted) ?? throw new RuntimeException('out of IDs'));

		$client = $this->createMock(S3ClientInterface::class);
		$this->externalStorage = new \stdClass();
		$locator = $this->createMock(S3ObjectLocator::class);
		$locator->method('locate')->willReturnCallback(function (File $file) use ($client): ?S3ObjectLocation {
			$key = $file->getInternalPath();
			if (str_starts_with($key, 'local/')) {
				return null;
			}
			return str_starts_with($key, 'primary/')
				? new S3ObjectLocation($client, 'primary', 'urn:oid:' . $file->getId(), true)
				: new S3ObjectLocation($client, 'external', $key);
		});
		$locator->method('locateIn')->willReturnCallback(fn (mixed $storage, string $path, int $fileId): S3ObjectLocation => str_starts_with($path, 'primary/')
			? new S3ObjectLocation($client, 'primary', 'urn:oid:' . $fileId, true)
			: new S3ObjectLocation($client, 'external', $path));

		$tag = $this->createMock(S3RecordTag::class);
		$tag->method('read')->willReturnCallback(fn (S3ObjectLocation $location): ?string => $this->tags[$location->key] ?? null);
		$tag->method('write')->willReturnCallback(function (S3ObjectLocation $location, string $recordId): void {
			if (isset($this->tagWriteFails[$location->key])) {
				throw new RuntimeException('AccessDenied');
			}
			$this->tags[$location->key] = $recordId;
		});

		$store = $this->createMock(IMetadataStore::class);
		$store->method('saveRecordId')->willReturnCallback(function (int $fileId, FieldValue $value): void {
			$this->saved[] = [$fileId, $value];
		});

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1796040000);
		$time->method('now')->willReturn(new DateTimeImmutable('@1796040000'));

		$root = $this->createMock(IRootFolder::class);
		$root->method('getFirstNodeById')->willReturnCallback(fn (int $id): ?File => $this->nodesById[$id] ?? null);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn($bron);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('instanceid')->willReturn('oc123');

		return new RecordIdService($this->links, $generator, $locator, $tag, $store, $root, $time, $appConfig, $config, $this->createMock(LoggerInterface::class));
	}

	private function file(int $id, string $path, int $storage = 4): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn($id);
		$file->method('getInternalPath')->willReturn($path);
		$this->links->fileCache[$id] = ['storage' => $storage, 'path' => $path];
		$this->nodesById[$id] = $file;
		return $file;
	}

	public function testAssignsANewIdAndTagsTheObject(): void {
		$link = $this->service()->ensure($this->file(103, 'folderG/g1.txt'));

		$this->assertNotNull($link);
		$this->assertSame(self::A, $link->getRecordId());
		$this->assertSame(103, $link->getFileId());
		$this->assertSame(4, $link->getStorageId());
		$this->assertSame('folderG/g1.txt', $link->getPath());
		$this->assertSame(RecordId::CARRIER_S3_TAG, $link->getCarrier());
		$this->assertSame(RecordId::TAG_OK, $link->getTagState());
		$this->assertSame(self::A, $this->tags['folderG/g1.txt']);
		$this->assertSame(103, $this->saved[0][0]);
		$this->assertSame([self::A], $this->saved[0][1]->values);
		$this->assertSame(Source::RecordId, $this->saved[0][1]->source);
		$this->assertSame(Field::Identificatie, $this->saved[0][1]->field);
		$this->assertSame('Nextcloud archiefmeta (oc123)', $this->saved[0][1]->details['identificatieBron']);
	}

	public function testKeepsTheIdAndRetagsANewVersionAfterRenameOrWrite(): void {
		$service = $this->service();
		$service->ensure($this->file(103, 'folderG/g1.txt'));

		// A move to another key, then a new upload that carries no tags.
		unset($this->tags['folderG/g1.txt']);
		$link = $service->ensure($this->file(103, 'archive/renamed.txt'));

		$this->assertSame(self::A, $link?->getRecordId());
		$this->assertSame('archive/renamed.txt', $link?->getPath());
		$this->assertSame(self::A, $this->tags['archive/renamed.txt']);
		$this->assertCount(1, $this->links->rows);
	}

	public function testAFileKeepsItsIdEvenWhenItsObjectCarriesAnother(): void {
		$service = $this->service();
		$service->ensure($this->file(103, 'a.txt'));
		$this->tags['a.txt'] = self::C;

		$this->assertSame(self::A, $service->ensure($this->file(103, 'a.txt'))?->getRecordId());
		$this->assertSame(self::A, $this->tags['a.txt']);
	}

	/**
	 * @return array<string, array{0: string, 1: int, 2: string, 3: int}>
	 */
	public static function crossStorageMoves(): array {
		return [
			'primary to external S3' => ['primary/a.txt', 4, 'archive/a.txt', 7],
			'external S3 to primary' => ['archive/a.txt', 7, 'primary/a.txt', 4],
			'primary to local' => ['primary/a.txt', 4, 'local/a.txt', 9],
			'local to external S3' => ['local/a.txt', 9, 'archive/a.txt', 7],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('crossStorageMoves')]
	public function testAMoveAcrossStoragesKeepsTheRecord(string $from, int $fromStorage, string $to, int $toStorage): void {
		$service = $this->service();
		$service->ensure($this->file(103, $from, $fromStorage));

		// Nextcloud copies the bytes to the other storage and deletes the source: a new file ID.
		$link = $service->ensure($this->file(204, $to, $toStorage), null, 103);

		$this->assertSame(self::A, $link?->getRecordId());
		$this->assertSame(204, $link?->getFileId());
		$this->assertSame(103, $link?->getRelinkedFrom());
		$this->assertSame($toStorage, $link?->getStorageId());
		$this->assertSame($to, $link?->getPath());
		$this->assertSame(RecordId::STATE_LINKED, $link?->getState());
		$this->assertCount(1, $this->links->rows);
		if (!str_starts_with($to, 'local/') && !str_starts_with($to, 'primary/')) {
			$this->assertSame(self::A, $this->tags[$to], 'the record travels with the new object');
		}
		$this->assertSame(str_starts_with($to, 'local/') ? RecordId::CARRIER_NEXTCLOUD : RecordId::CARRIER_S3_TAG, $link?->getCarrier());
	}

	public function testAMoveWithoutAKnownSourceGetsANewRecord(): void {
		$service = $this->service();
		$service->ensure($this->file(103, 'primary/a.txt'));
		$link = $service->ensure($this->file(204, 'archive/b.txt', 7), null, 999);
		$this->assertSame(self::B, $link?->getRecordId());
	}

	public function testAMoveWithinAStorageKeepsTheFileAndRecord(): void {
		$service = $this->service();
		$service->ensure($this->file(103, 'archive/a.txt'));
		$link = $service->ensure($this->file(103, 'archive/sub/a.txt'), null, 103);
		$this->assertSame(self::A, $link?->getRecordId());
		$this->assertNull($link?->getRelinkedFrom());
	}

	public function testACopyGetsANewIdAndOverwritesTheCopiedTag(): void {
		$service = $this->service();
		$source = $this->file(103, 'a.txt');
		$service->ensure($source);
		$this->tags['copy.txt'] = self::A;

		$copy = $service->ensure($this->file(120, 'copy.txt'), $source);

		$this->assertSame(self::B, $copy?->getRecordId());
		$this->assertSame(self::A, $copy?->getCopiedFrom());
		$this->assertSame(self::B, $this->tags['copy.txt']);
		$this->assertSame(self::A, $this->links->findByFileId(103)?->getRecordId());
	}

	public function testAnObjectCarryingTheIdOfALiveFileIsTreatedAsACopyEvenWithoutCopyEvent(): void {
		$service = $this->service();
		$service->ensure($this->file(103, 'a.txt'));
		$this->tags['copy.txt'] = self::A;

		$copy = $service->ensure($this->file(120, 'copy.txt'));

		$this->assertSame(self::B, $copy?->getRecordId());
		$this->assertSame(self::A, $copy?->getCopiedFrom());
	}

	public function testANewFileIdForTheSameObjectTakesTheRecordOver(): void {
		$service = $this->service();
		$service->ensure($this->file(107, 'folderG/g1.txt'));
		unset($this->links->fileCache[107]);

		$link = $service->ensure($this->file(111, 'folderG/g1.txt'));

		$this->assertSame(self::A, $link?->getRecordId());
		$this->assertSame(111, $link?->getFileId());
		$this->assertSame(107, $link?->getRelinkedFrom());
		$this->assertSame(1796040000, $link?->getRelinkedAt());
		$this->assertCount(1, $this->links->rows);
	}

	public function testAnUnknownTaggedIdIsAdopted(): void {
		$this->tags['restored.txt'] = self::C;

		$link = $this->service()->ensure($this->file(200, 'restored.txt'));

		$this->assertSame(self::C, $link?->getRecordId());
		$this->assertNull($link?->getCopiedFrom());
		$this->assertSame([self::A, self::B, self::C], $this->minted);
	}

	public function testAFailingTagKeepsTheIdInNextcloudAndRetriesLater(): void {
		$service = $this->service();
		$this->tagWriteFails['locked.txt'] = true;

		$link = $service->ensure($this->file(300, 'locked.txt'));
		$this->assertSame(RecordId::TAG_FAILED, $link?->getTagState());
		$this->assertSame(self::A, $this->links->findByFileId(300)?->getRecordId());
		$this->assertSame('failed', $this->saved[0][1]->details['tagState']);

		unset($this->tagWriteFails['locked.txt']);
		$link = $service->ensure($this->file(300, 'locked.txt'));
		$this->assertSame(RecordId::TAG_OK, $link?->getTagState());
		$this->assertSame(self::A, $this->tags['locked.txt']);
	}

	public function testStorageWithoutS3KeepsTheIdInNextcloudOnly(): void {
		$link = $this->service('Gemeente Voorbeeld')->ensure($this->file(400, 'local/note.txt', 1));

		$this->assertSame(RecordId::CARRIER_NEXTCLOUD, $link?->getCarrier());
		$this->assertSame(RecordId::TAG_NONE, $link?->getTagState());
		$this->assertSame([], $this->tags);
		$this->assertSame('Gemeente Voorbeeld', $this->saved[0][1]->details['identificatieBron']);
		$this->assertArrayNotHasKey('tagState', $this->saved[0][1]->details);
	}

	public function testFoldersGetNoId(): void {
		$this->assertNull($this->service()->ensure($this->createMock(Folder::class)));
	}

	public function testAConcurrentInsertForTheSameFileWins(): void {
		$service = $this->service();
		$winner = new RecordLink();
		$winner->setRecordId(self::C);
		$winner->setFileId(500);
		$this->links->concurrentRow = $winner;

		$this->assertSame(self::C, $service->ensure($this->file(500, 'race.txt'))?->getRecordId());
		$this->assertCount(1, $this->links->rows);
	}

	public function testRelinkOnCacheInsertFollowsTheObject(): void {
		$service = $this->service();
		$service->ensure($this->file(107, 'folderG/g1.txt'));
		unset($this->links->fileCache[107]);
		$this->file(111, 'folderG/g1.txt');

		$link = $service->relinkInserted($this->externalStorage, 'folderG/g1.txt', 111);

		$this->assertSame(111, $link?->getFileId());
		$this->assertSame(107, $link?->getRelinkedFrom());
		$this->assertSame(111, end($this->saved)[0]);
		$this->assertSame('107', end($this->saved)[1]->details['relinkedFrom']);
	}

	public function testRelinkOnCacheInsertLeavesCopiesNewFilesAndPrimaryStorageAlone(): void {
		$service = $this->service();
		$service->ensure($this->file(107, 'a.txt'));
		$this->tags['copy.txt'] = self::A;
		$this->file(120, 'copy.txt');

		$this->assertNull($service->relinkInserted($this->externalStorage, 'copy.txt', 120));
		$this->assertNull($service->relinkInserted($this->externalStorage, 'new.txt', 121));
		$this->assertNull($service->relinkInserted($this->externalStorage, 'primary/x', 122));
		$this->assertNull($service->relinkInserted($this->externalStorage, 'a.txt', 107));
		$this->assertSame(107, $this->links->findByRecordId(self::A)?->getFileId());
	}

	public function testRemovedEntryIsRelinkedWhenTheObjectIsAlreadyBack(): void {
		$service = $this->service();
		$service->ensure($this->file(107, 'folderG/g1.txt'));
		unset($this->links->fileCache[107]);
		$this->file(111, 'folderG/g1.txt');

		$service->handleRemoved($this->externalStorage, 'folderG/g1.txt', 107, 4);

		$this->assertSame(111, $this->links->findByRecordId(self::A)?->getFileId());
		$this->assertSame(RecordId::STATE_LINKED, $this->links->findByRecordId(self::A)?->getState());
	}

	public function testRemovedEntryWithoutSuccessorIsMissing(): void {
		$service = $this->service();
		$service->ensure($this->file(107, 'gone.txt'));
		unset($this->links->fileCache[107]);

		$service->handleRemoved($this->externalStorage, 'gone.txt', 107, 4);
		$service->handleRemoved($this->externalStorage, 'other.txt', 999, 4);

		$this->assertSame(RecordId::STATE_MISSING, $this->links->findByRecordId(self::A)?->getState());
	}

	public function testResolveFindsTheCurrentFileAndRepairsAStaleLink(): void {
		$service = $this->service();
		$service->ensure($this->file(107, 'folderG/g1.txt'));

		$this->assertSame(107, $service->resolve(strtoupper(self::A))?->getFileId());

		unset($this->links->fileCache[107]);
		$this->file(111, 'folderG/g1.txt');
		$link = $service->resolve(self::A);
		$this->assertSame(111, $link?->getFileId());
		$this->assertSame(RecordId::STATE_LINKED, $link?->getState());

		$this->assertNull($service->resolve(self::C));
		$this->assertNull($service->resolve('not-a-uuid'));
	}

	public function testResolveMarksARecordMissingWhenNoFileCarriesIt(): void {
		$service = $this->service();
		$service->ensure($this->file(107, 'x.txt'));
		unset($this->links->fileCache[107]);
		$this->file(150, 'x.txt');
		$this->tags['x.txt'] = self::C;

		$link = $service->resolve(self::A);

		$this->assertSame(RecordId::STATE_MISSING, $link?->getState());
		$this->assertSame(107, $link?->getFileId());

		$this->links->fileCache[107] = ['storage' => 4, 'path' => 'x.txt'];
		$this->assertSame(RecordId::STATE_LINKED, $service->resolve(self::A)?->getState());
	}

	public function testForFileAndToFieldValue(): void {
		$service = $this->service();
		$this->assertNull($service->forFile(103));
		$service->ensure($this->file(103, 'local/a.txt', 1));

		$value = $service->toFieldValue($service->forFile(103) ?? throw new RuntimeException());

		$this->assertSame([self::A], $value->values);
		$this->assertSame(['identificatieBron' => 'Nextcloud archiefmeta (oc123)', 'carrier' => 'nextcloud'], $value->details);
	}
}
