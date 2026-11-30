<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Controller;

use OCA\ArchiefMeta\Controller\RecordController;
use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class RecordControllerTest extends TestCase {
	private const ID = '019ad3f2-6a1b-7c3d-8e4f-00000000000a';

	private function link(string $state = RecordId::STATE_LINKED): RecordLink {
		$link = new RecordLink();
		$link->setRecordId(self::ID);
		$link->setFileId(111);
		$link->setState($state);
		return $link;
	}

	private function controller(?RecordLink $link, ?File $visible, bool $loggedIn = true): RecordController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('recordtest');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($loggedIn ? $user : null);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getFirstNodeById')->with(111)->willReturn($visible);
		$userFolder->method('getRelativePath')->willReturnCallback(static fn (string $path): string => substr($path, strlen('/recordtest/files')));
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('recordtest')->willReturn($userFolder);

		$recordIds = $this->createMock(RecordIdService::class);
		$recordIds->method('resolve')->willReturn($link);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		return new RecordController('archiefmeta', $this->createMock(IRequest::class), $session, $root, $recordIds, $l);
	}

	public function testResolvesToTheCurrentFileOfTheUser(): void {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(111);
		$file->method('getPath')->willReturn('/recordtest/files/ext-partial/folderG/g1.txt');
		$file->method('getName')->willReturn('g1.txt');

		$response = $this->controller($this->link(), $file)->resolve(self::ID);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['recordId' => self::ID, 'fileId' => 111, 'path' => '/ext-partial/folderG/g1.txt', 'name' => 'g1.txt'], $response->getData());
	}

	public function testUnknownMissingInaccessibleAndAnonymousLookAlike(): void {
		$file = $this->createMock(File::class);
		$answers = [
			$this->controller(null, $file)->resolve(self::ID),
			$this->controller($this->link(RecordId::STATE_MISSING), $file)->resolve(self::ID),
			$this->controller($this->link(), null)->resolve(self::ID),
			$this->controller($this->link(), $file, false)->resolve(self::ID),
			$this->controller($this->link(), $file)->resolve('not-a-record-id-but-36-characters-xx'),
		];
		foreach ($answers as $answer) {
			$this->assertSame(Http::STATUS_NOT_FOUND, $answer->getStatus());
			$this->assertSame(['message' => 'Record not found'], $answer->getData());
		}
	}

	public function testIsAReadOnlyRouteForRegularUsers(): void {
		$method = new ReflectionMethod(RecordController::class, 'resolve');
		$this->assertSame('GET', $method->getAttributes(ApiRoute::class)[0]->getArguments()['verb']);
		$this->assertCount(1, $method->getAttributes(NoAdminRequired::class));
	}
}
