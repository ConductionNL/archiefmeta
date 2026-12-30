<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Storage;

use DateTimeImmutable;
use OCA\ArchiefMeta\Model\Field;
use OCA\ArchiefMeta\Model\FieldValue;
use OCA\ArchiefMeta\Model\Source;
use OCA\ArchiefMeta\Storage\FilesMetadataStore;
use OCP\Files\File;
use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\FilesMetadata\Model\IFilesMetadata;
use OCP\FilesMetadata\Model\IMetadataValueWrapper;
use PHPUnit\Framework\TestCase;

class FilesMetadataStoreTest extends TestCase {
	public function testRegistersEveryFieldAsForbiddenToEdit(): void {
		$manager = $this->createMock(IFilesMetadataManager::class);
		$registered = [];
		$manager->expects($this->exactly(7))->method('initMetadata')
			->willReturnCallback(function (string $key, string $type, bool $indexed, int $edit) use (&$registered): void {
				$registered[$key] = [$type, $indexed, $edit];
			});

		(new FilesMetadataStore($manager))->registerFields();

		$this->assertSame([
			'archiefmeta-classificatie' => [IMetadataValueWrapper::TYPE_ARRAY, false, IMetadataValueWrapper::EDIT_FORBIDDEN],
			'archiefmeta-bewaartermijn' => [IMetadataValueWrapper::TYPE_ARRAY, false, IMetadataValueWrapper::EDIT_FORBIDDEN],
			'archiefmeta-waardering' => [IMetadataValueWrapper::TYPE_ARRAY, false, IMetadataValueWrapper::EDIT_FORBIDDEN],
			'archiefmeta-informatiecategorie' => [IMetadataValueWrapper::TYPE_ARRAY, false, IMetadataValueWrapper::EDIT_FORBIDDEN],
			'archiefmeta-zorgdrager' => [IMetadataValueWrapper::TYPE_ARRAY, false, IMetadataValueWrapper::EDIT_FORBIDDEN],
			'archiefmeta-identificatie' => [IMetadataValueWrapper::TYPE_ARRAY, false, IMetadataValueWrapper::EDIT_FORBIDDEN],
			'archiefmeta-record-id' => [IMetadataValueWrapper::TYPE_ARRAY, false, IMetadataValueWrapper::EDIT_FORBIDDEN],
		], $registered);
	}

	public function testSaveWritesForbiddenValuesAndRemovesStaleFields(): void {
		$value = new FieldValue(Field::Classificatie, ['Openbaar'], Source::S3ObjectMetadata, new DateTimeImmutable('2026-11-16T10:00:00+00:00'));

		$metadata = $this->createMock(IFilesMetadata::class);
		$metadata->method('hasKey')->willReturnCallback(fn (string $key): bool => $key === 'archiefmeta-zorgdrager');
		$metadata->expects($this->once())->method('setArray')->with('archiefmeta-classificatie', $value->toArray());
		$metadata->expects($this->once())->method('setEditPermission')->with('archiefmeta-classificatie', IMetadataValueWrapper::EDIT_FORBIDDEN);
		$metadata->expects($this->once())->method('unset')->with('archiefmeta-zorgdrager');

		$manager = $this->createMock(IFilesMetadataManager::class);
		$manager->expects($this->once())->method('getMetadata')->with(42, true)->willReturn($metadata);
		$manager->expects($this->once())->method('saveMetadata')->with($metadata);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);

		(new FilesMetadataStore($manager))->save($file, [$value]);
	}

	public function testLoadReturnsStoredValuesInFieldOrder(): void {
		$zorgdrager = new FieldValue(Field::Zorgdrager, ['A', 'B'], Source::Administrator, new DateTimeImmutable('2026-11-16T10:00:00+00:00'));
		$classificatie = new FieldValue(Field::Classificatie, ['Intern'], Source::S3ObjectTags, new DateTimeImmutable('2026-11-16T10:00:00+00:00'));
		$stored = [
			'archiefmeta-zorgdrager' => $zorgdrager->toArray(),
			'archiefmeta-classificatie' => $classificatie->toArray(),
			'archiefmeta-identificatie' => ['garbage' => true],
		];

		$metadata = $this->createMock(IFilesMetadata::class);
		$metadata->method('hasKey')->willReturnCallback(fn (string $key): bool => isset($stored[$key]));
		$metadata->method('getArray')->willReturnCallback(fn (string $key): array => $stored[$key]);
		$manager = $this->createMock(IFilesMetadataManager::class);
		$manager->method('getMetadata')->with(42)->willReturn($metadata);

		$values = (new FilesMetadataStore($manager))->load(42);

		$this->assertEquals([$classificatie, $zorgdrager], $values);
	}

	public function testLoadWithoutMetadataIsEmpty(): void {
		$manager = $this->createMock(IFilesMetadataManager::class);
		$manager->method('getMetadata')->willThrowException(new FilesMetadataNotFoundException());

		$this->assertSame([], (new FilesMetadataStore($manager))->load(42));
	}

	public function testRecordIdIsSavedForbiddenAndLoadedBack(): void {
		$value = new FieldValue(Field::Identificatie, ['0192f3a0-0000-7000-8000-000000000001'], Source::RecordId, new DateTimeImmutable('2026-11-30T10:00:00+00:00'), ['carrier' => 's3-object-tag']);
		$stored = [];
		$metadata = $this->createMock(IFilesMetadata::class);
		$metadata->method('setArray')->willReturnCallback(function (string $key, array $data) use (&$stored, $metadata): IFilesMetadata {
			$stored[$key] = $data;
			return $metadata;
		});
		$metadata->expects($this->once())->method('setEditPermission')->with('archiefmeta-record-id', IMetadataValueWrapper::EDIT_FORBIDDEN);
		$metadata->method('hasKey')->willReturnCallback(function (string $key) use (&$stored): bool {
			return isset($stored[$key]);
		});
		$metadata->method('getArray')->willReturnCallback(function (string $key) use (&$stored): array {
			return $stored[$key];
		});
		$manager = $this->createMock(IFilesMetadataManager::class);
		$manager->method('getMetadata')->willReturn($metadata);
		$manager->expects($this->once())->method('saveMetadata')->with($metadata);
		$store = new FilesMetadataStore($manager);

		$store->saveRecordId(42, $value);

		$this->assertEquals($value, $store->loadRecordId(42));
	}

	public function testRecordIdIsNullWhenAbsent(): void {
		$metadata = $this->createMock(IFilesMetadata::class);
		$metadata->method('hasKey')->willReturn(false);
		$manager = $this->createMock(IFilesMetadataManager::class);
		$manager->method('getMetadata')->willReturnOnConsecutiveCalls($metadata, $this->throwException(new FilesMetadataNotFoundException()));
		$store = new FilesMetadataStore($manager);

		$this->assertNull($store->loadRecordId(42));
		$this->assertNull($store->loadRecordId(43));
	}
}
