<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Command;

use OCA\ArchiefMeta\Service\ResolverExporter;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ archiefmeta:resolver:export
 */
class ResolverExport extends Command {
	public function __construct(
		private ResolverExporter $exporter,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('archiefmeta:resolver:export')
			->setDescription('Send every record ID and its state to the external resolver');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$count = $this->exporter->exportAll();
		} catch (RuntimeException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return self::FAILURE;
		}
		$output->writeln('Sent ' . $count . ' records to the resolver for ' . $this->exporter->nextcloudUrl());
		return self::SUCCESS;
	}
}
