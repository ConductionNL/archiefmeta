<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Command;

use InvalidArgumentException;
use OCA\ArchiefMeta\Retention\DestructionService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ archiefmeta:destruction:register <reference> --date=YYYY-MM-DD --decided-by=<who> <record-id>...
 */
class DestructionRegister extends Command {
	public function __construct(
		private DestructionService $destruction,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('archiefmeta:destruction:register')
			->setDescription('Register a destruction decision for one or more record IDs')
			->addArgument('reference', InputArgument::REQUIRED, 'The reference of the decision')
			->addArgument('record-id', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Record IDs the decision covers')
			->addOption('date', null, InputOption::VALUE_REQUIRED, 'The date the decision was taken (YYYY-MM-DD)')
			->addOption('decided-by', null, InputOption::VALUE_REQUIRED, 'Who took the decision')
			->addOption('registered-by', null, InputOption::VALUE_REQUIRED, 'The Nextcloud user registering it', 'occ');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			/** @var list<string> $ids */
			$ids = (array)$input->getArgument('record-id');
			$decision = $this->destruction->register(
				(string)$input->getArgument('reference'),
				(string)$input->getOption('date'),
				(string)$input->getOption('decided-by'),
				array_map('strval', $ids),
				(string)$input->getOption('registered-by'),
			);
		} catch (InvalidArgumentException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return self::FAILURE;
		}
		$output->writeln('Registered destruction decision ' . $decision->getReference() . ' for ' . count($decision->recordIdList()) . ' record(s)');
		return self::SUCCESS;
	}
}
