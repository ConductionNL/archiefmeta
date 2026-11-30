<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Controller;

use DateTimeImmutable;
use OCA\ArchiefMeta\Controller\MetadataController;
use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Model\Field;
use OCA\ArchiefMeta\Model\FieldValue;
use OCA\ArchiefMeta\Model\Source;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCA\ArchiefMeta\Storage\IMetadataStore;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class MetadataControllerTest extends TestCase {
	private function controller(?File $visible, IMetadataStore $store, bool $loggedIn = true, ?RecordIdService $recordIds = null): MetadataController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($loggedIn ? $user : null);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getFirstNodeById')->willReturn($visible);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('bob')->willReturn($userFolder);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		return new MetadataController('archiefmeta', $this->createMock(IRequest::class), $session, $root, $store, $recordIds ?? $this->createMock(RecordIdService::class), $l);
	}

	public function testReturnsEveryFieldWithSourceForAnAccessibleFile(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$store = $this->createMock(IMetadataStore::class);
		$store->method('load')->with(42)->willReturn([
			new FieldValue(Field::Bewaartermijn, ['2036-01-01T00:00:00+00:00'], Source::S3ObjectLock, new DateTimeImmutable('2026-11-16T10:00:00+00:00'), ['mode' => 'GOVERNANCE']),
		]);

		$response = $this->controller($file, $store)->show(42);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(42, $data['fileId']);
		$this->assertSame(['classificatie', 'bewaartermijn', 'waardering', 'informatiecategorie', 'zorgdrager', 'identificatie'], array_column($data['fields'], 'field'));
		$this->assertNull($data['fields'][0]['value']);
		$this->assertSame([
			'values' => ['2036-01-01T00:00:00+00:00'],
			'source' => 's3-object-lock',
			'readAt' => '2026-11-16T10:00:00+00:00',
			'details' => ['mode' => 'GOVERNANCE'],
			'sourceLabel' => 'Storage layer (S3 Object Lock)',
			'storageLayer' => true,
		], $data['fields'][1]['value']);
	}

	public function testRecordIdIsAnExtraIdentificatieThatReplacesTheFileIdFallback(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$at = new DateTimeImmutable('2026-11-30T10:00:00+00:00');
		$store = $this->createMock(IMetadataStore::class);
		$store->method('load')->willReturnOnConsecutiveCalls(
			[new FieldValue(Field::Identificatie, ['42'], Source::NextcloudFileId, $at)],
			[],
			[new FieldValue(Field::Identificatie, ['ZK-2026-0042'], Source::S3ObjectMetadata, $at)],
		);
		$link = new RecordLink();
		$link->setRecordId('019ad3f2-6a1b-7c3d-8e4f-00000000000a');
		$recordIds = $this->createMock(RecordIdService::class);
		$recordIds->method('forFile')->with(42)->willReturn($link);
		$recordIds->method('toFieldValue')->with($link)->willReturn(new FieldValue(Field::Identificatie, ['019ad3f2-6a1b-7c3d-8e4f-00000000000a'], Source::RecordId, $at, ['carrier' => 's3-object-tag']));
		$controller = $this->controller($file, $store, true, $recordIds);

		$fields = $controller->show(42)->getData()['fields'];
		$this->assertSame(['classificatie', 'bewaartermijn', 'waardering', 'informatiecategorie', 'zorgdrager', 'identificatie-record-id'], array_column($fields, 'key'));
		$this->assertSame('identificatie', $fields[5]['field']);
		$this->assertSame('archiefmeta-record-id', $fields[5]['value']['source']);
		$this->assertSame('Record ID issued by this Nextcloud', $fields[5]['value']['sourceLabel']);

		$fields = $controller->show(42)->getData()['fields'];
		$this->assertSame('identificatie-record-id', $fields[5]['key']);

		$fields = $controller->show(42)->getData()['fields'];
		$this->assertSame(['ZK-2026-0042'], $fields[5]['value']['values']);
		$this->assertSame('identificatie-record-id', $fields[6]['key']);
	}

	public function testFileTheUserCannotSeeIsNotFound(): void {
		$store = $this->createMock(IMetadataStore::class);
		$store->expects($this->never())->method('load');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller(null, $store)->show(42)->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller(null, $store, false)->show(42)->getStatus());
	}

	public function testOffersNoWriteEndpoint(): void {
		$verbs = [];
		foreach ((new ReflectionClass(MetadataController::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
			foreach ($method->getAttributes(ApiRoute::class) as $attribute) {
				$verbs[] = $attribute->getArguments()['verb'];
			}
		}
		$this->assertSame(['GET'], $verbs);
	}
}
