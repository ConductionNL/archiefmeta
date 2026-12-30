<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\BackgroundJob;

use OCA\ArchiefMeta\Service\ResolverExporter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Sends the records to the external resolver every 15 minutes, when one is configured.
 */
class ResolverExport extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ResolverExporter $exporter,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	/**
	 * @param mixed $argument
	 */
	#[\Override]
	protected function run($argument): void {
		if (!$this->exporter->configured()) {
			return;
		}
		try {
			$this->exporter->exportAll();
		} catch (Throwable $e) {
			$this->logger->warning('archiefmeta: resolver export failed: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
