<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Controller;

use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Resolves a durable record ID to the file that holds the record now. Read only.
 */
class RecordController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IRootFolder $rootFolder,
		private RecordIdService $recordIds,
		private IL10N $l,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Returns the current file ID and path of a record, for a record in a file the
	 * current user can access.
	 *
	 * The record is looked up first, then the file is searched in the user's own
	 * folder. An unknown record and a record in a file the user cannot access give
	 * the same answer, so the endpoint does not reveal which record IDs exist.
	 *
	 * @param string $recordId the record ID (a UUID)
	 * @return DataResponse<Http::STATUS_OK, array{recordId: string, fileId: int, path: string, name: string}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: the record and its current file
	 * 404: the record is unknown, no file holds it any more, or the user cannot access that file
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/records/{recordId}', requirements: ['recordId' => '[0-9a-fA-F-]{36}'])]
	public function resolve(string $recordId): DataResponse {
		$notFound = new DataResponse(['message' => $this->l->t('Record not found')], Http::STATUS_NOT_FOUND);
		$user = $this->userSession->getUser();
		if ($user === null || RecordId::normalise($recordId) === null) {
			return $notFound;
		}

		$link = $this->recordIds->resolve($recordId);
		if ($link === null || $link->getState() !== RecordId::STATE_LINKED) {
			return $notFound;
		}
		$userFolder = $this->rootFolder->getUserFolder($user->getUID());
		$node = $userFolder->getFirstNodeById($link->getFileId());
		if ($node === null) {
			return $notFound;
		}

		return new DataResponse([
			'recordId' => $link->getRecordId(),
			'fileId' => $node->getId(),
			'path' => (string)$userFolder->getRelativePath($node->getPath()),
			'name' => $node->getName(),
		]);
	}
}
