<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Service;

use OCA\ArchiefMeta\AppInfo\Application;
use OCA\ArchiefMeta\Db\RecordLinkMapper;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Feeds an external resolver with the records this Nextcloud holds.
 *
 * The resolver (resolver/ in this repository) keeps an index from record ID to the
 * Nextcloud that holds it, and redirects /r/<record-id> to that Nextcloud's
 * /apps/archiefmeta/r/<record-id>. Only record IDs and their state are sent; no
 * paths, names or content. Off until the admin sets resolver_url and resolver_token.
 */
class ResolverExporter {
	public const KEY_URL = 'resolver_url';
	public const KEY_TOKEN = 'resolver_token';
	public const KEY_PUBLIC_URL = 'resolver_nextcloud_url';
	private const BATCH = 500;

	public function __construct(
		private RecordLinkMapper $records,
		private IClientService $clients,
		private IAppConfig $appConfig,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
	) {
	}

	public function configured(): bool {
		return $this->value(self::KEY_URL) !== '' && $this->value(self::KEY_TOKEN) !== '';
	}

	/** The base URL of this Nextcloud as the resolver should redirect to it. */
	public function nextcloudUrl(): string {
		$url = $this->value(self::KEY_PUBLIC_URL);
		return rtrim($url !== '' ? $url : $this->urlGenerator->getAbsoluteURL('/'), '/');
	}

	/**
	 * Sends every record to the resolver, in batches.
	 *
	 * @return int the number of records sent
	 * @throws RuntimeException when the resolver is not configured or refuses
	 */
	public function exportAll(): int {
		if (!$this->configured()) {
			throw new RuntimeException('No resolver configured (resolver_url, resolver_token)');
		}
		$sent = 0;
		$offset = 0;
		do {
			$page = $this->records->findPage($offset, self::BATCH);
			$offset += self::BATCH;
			if ($page === []) {
				break;
			}
			$records = array_map(static fn ($link): array => ['recordId' => $link->getRecordId(), 'state' => $link->getState()], $page);
			$this->send($records);
			$sent += count($records);
		} while (count($page) === self::BATCH);
		$this->logger->info('archiefmeta: sent {count} records to the resolver', ['count' => $sent]);
		return $sent;
	}

	/**
	 * @param list<array{recordId: string, state: string}> $records
	 */
	private function send(array $records): void {
		$response = $this->clients->newClient()->post(rtrim($this->value(self::KEY_URL), '/') . '/api/records', [
			'headers' => [
				'Authorization' => 'Bearer ' . $this->value(self::KEY_TOKEN),
				'Content-Type' => 'application/json',
			],
			'body' => json_encode(['nextcloud' => $this->nextcloudUrl(), 'records' => $records], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
			'timeout' => 30,
		]);
		if ($response->getStatusCode() >= 300) {
			throw new RuntimeException('The resolver answered HTTP ' . $response->getStatusCode());
		}
	}

	private function value(string $key): string {
		return trim($this->appConfig->getValueString(Application::APP_ID, $key, ''));
	}
}
