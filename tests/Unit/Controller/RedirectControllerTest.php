<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Controller;

use OCA\ArchiefMeta\Controller\RedirectController;
use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RedirectControllerTest extends TestCase {
	private const RID = '01a27f81-c450-7538-98e1-238f6111a58a';

	private function controller(?string $state, bool $visible = true, bool $loggedIn = true): RedirectController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($loggedIn ? $user : null);
		$link = null;
		if ($state !== null) {
			$link = new RecordLink();
			$link->setRecordId(self::RID);
			$link->setFileId(42);
			$link->setState($state);
		}
		$recordIds = $this->createMock(RecordIdService::class);
		$recordIds->method('resolve')->willReturn($link);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getFirstNodeById')->willReturn($visible ? $file : null);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($userFolder);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $url): string => 'https://cloud.example.org' . $url);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with($this->anything(), $this->callback(static fn (array $c): bool => $c['recordId'] === self::RID));
		return new RedirectController('archiefmeta', $this->createMock(IRequest::class), $session, $root, $recordIds, $urls, $logger);
	}

	public function testRedirectsToTheCurrentFile(): void {
		$response = $this->controller(RecordId::STATE_LINKED)->follow(self::RID);
		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame('https://cloud.example.org/index.php/f/42', $response->getRedirectURL());
	}

	public function testNotFoundWhenUnknownMissingOrInvisible(): void {
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller(null)->follow(self::RID)->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller(RecordId::STATE_MISSING)->follow(self::RID)->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller(RecordId::STATE_LINKED, false)->follow(self::RID)->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller(RecordId::STATE_LINKED, true, false)->follow(self::RID)->getStatus());
	}
}
