<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Controller;

use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The landing point of a durable reference: /apps/archiefmeta/r/<record-id>.
 *
 * A resolver outside Nextcloud redirects here; this route redirects on to the
 * file that holds the record now. Nextcloud's own login and sharing rules apply:
 * a user who cannot access the file gets the same 404 as for an unknown record.
 */
class RedirectController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IRootFolder $rootFolder,
		private RecordIdService $recordIds,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param string $recordId the record ID (a UUID)
	 * @return Response<Http::STATUS_NOT_FOUND, array{}>|RedirectResponse<Http::STATUS_SEE_OTHER, array{}>
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/r/{recordId}', requirements: ['recordId' => '[0-9a-fA-F-]{36}'])]
	public function follow(string $recordId): Response {
		$user = $this->userSession->getUser();
		$link = ($user === null || RecordId::normalise($recordId) === null) ? null : $this->recordIds->resolve($recordId);
		$node = null;
		if ($user !== null && $link !== null && $link->getState() === RecordId::STATE_LINKED) {
			$node = $this->rootFolder->getUserFolder($user->getUID())->getFirstNodeById($link->getFileId());
		}
		$this->logger->info('archiefmeta: record {record} resolved by {user}: {result}', [
			'record' => $recordId,
			'recordId' => $recordId,
			'user' => $user?->getUID(),
			'result' => $node === null ? 'not found' : 'file ' . $node->getId(),
		]);
		if ($node === null) {
			$response = new Response();
			$response->setStatus(Http::STATUS_NOT_FOUND);
			return $response;
		}
		return new RedirectResponse($this->urlGenerator->getAbsoluteURL('/index.php/f/' . $node->getId()));
	}
}
