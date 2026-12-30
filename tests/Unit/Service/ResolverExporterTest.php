<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Service;

use OCA\ArchiefMeta\BackgroundJob\ResolverExport as ResolverExportJob;
use OCA\ArchiefMeta\Command\ResolverExport;
use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Db\RecordLinkMapper;
use OCA\ArchiefMeta\Service\ResolverExporter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class ResolverExporterTest extends TestCase {
	/** @var list<array{0: string, 1: array<string, mixed>}> */
	private array $posts = [];

	/**
	 * @param array<string, string> $config
	 */
	private function exporter(array $config, int $records = 3, int $status = 200): ResolverExporter {
		$links = [];
		for ($i = 0; $i < $records; $i++) {
			$link = new RecordLink();
			$link->setRecordId(sprintf('01a27f81-c450-7538-98e1-%012d', $i));
			$link->setState($i === 0 ? 'missing' : 'linked');
			$links[] = $link;
		}
		$mapper = $this->createMock(RecordLinkMapper::class);
		$mapper->method('findPage')->willReturnCallback(static fn (int $offset, int $limit): array => array_slice($links, $offset, $limit));
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(function (string $url, array $options) use ($response): IResponse {
			$this->posts[] = [$url, $options];
			return $response;
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key): string => $config[$key] ?? '');
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.example.org/');
		return new ResolverExporter($mapper, $clients, $appConfig, $urls, $this->createMock(LoggerInterface::class));
	}

	private const CONFIG = ['resolver_url' => 'https://resolver.example.org/', 'resolver_token' => 'tok'];

	public function testSendsRecordIdsAndStatesOnly(): void {
		$this->assertSame(3, $this->exporter(self::CONFIG)->exportAll());
		[$url, $options] = $this->posts[0];
		$this->assertSame('https://resolver.example.org/api/records', $url);
		$this->assertSame('Bearer tok', $options['headers']['Authorization']);
		$body = json_decode($options['body'], true);
		$this->assertSame('https://cloud.example.org', $body['nextcloud']);
		$this->assertSame(['recordId' => '01a27f81-c450-7538-98e1-000000000000', 'state' => 'missing'], $body['records'][0]);
		$this->assertSame(['recordId', 'state'], array_keys($body['records'][1]));
	}

	public function testSendsInBatches(): void {
		$this->assertSame(1001, $this->exporter(self::CONFIG, 1001)->exportAll());
		$this->assertCount(3, $this->posts);
	}

	public function testUsesTheConfiguredNextcloudUrl(): void {
		$this->assertSame('https://public.example.org', $this->exporter(self::CONFIG + ['resolver_nextcloud_url' => 'https://public.example.org/'])->nextcloudUrl());
	}

	public function testRefusesWithoutConfigurationOrOnAnError(): void {
		$this->assertFalse($this->exporter([])->configured());
		try {
			$this->exporter([])->exportAll();
			$this->fail('expected an exception');
		} catch (RuntimeException) {
		}
		$this->expectException(RuntimeException::class);
		$this->exporter(self::CONFIG, 1, 401)->exportAll();
	}

	public function testCommandAndJob(): void {
		$output = new BufferedOutput();
		$this->assertSame(0, (new ResolverExport($this->exporter(self::CONFIG)))->run(new ArrayInput([]), $output));
		$this->assertStringContainsString('Sent 3 records', $output->fetch());
		$this->assertSame(1, (new ResolverExport($this->exporter([])))->run(new ArrayInput([]), $output));

		$this->posts = [];
		$job = new ResolverExportJob($this->createMock(ITimeFactory::class), $this->exporter(self::CONFIG), $this->createMock(LoggerInterface::class));
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
		$this->assertCount(1, $this->posts);
		$quiet = new ResolverExportJob($this->createMock(ITimeFactory::class), $this->exporter([]), $this->createMock(LoggerInterface::class));
		(new \ReflectionMethod($quiet, 'run'))->invoke($quiet, null);
		$failing = new ResolverExportJob($this->createMock(ITimeFactory::class), $this->exporter(self::CONFIG, 1, 500), $this->createMock(LoggerInterface::class));
		(new \ReflectionMethod($failing, 'run'))->invoke($failing, null);
		$this->addToAssertionCount(1);
	}
}
