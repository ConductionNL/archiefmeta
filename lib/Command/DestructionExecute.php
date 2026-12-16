<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Command;

use InvalidArgumentException;
use OCA\ArchiefMeta\Retention\DestructionService;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ archiefmeta:destruction:execute <reference> [--json]
 */
class DestructionExecute extends Command {
	public function __construct(
		private DestructionService $destruction,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('archiefmeta:destruction:execute')
			->setDescription('Carry out a registered destruction decision: delete every version of its records in the storage')
			->addArgument('reference', InputArgument::REQUIRED, 'The reference of the decision')
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'Who carries it out, for the log', 'occ')
			->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$results = $this->destruction->execute((string)$input->getArgument('reference'), (string)$input->getOption('user'));
		} catch (InvalidArgumentException|RuntimeException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return self::FAILURE;
		}
		if ($input->getOption('json')) {
			$output->writeln(json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		} else {
			foreach ($results as $result) {
				$output->writeln(sprintf('%s  %s  %s (%d versions deleted)', $result['recordId'], $result['result'], $result['reason'], $result['versionsDeleted']));
			}
		}
		foreach ($results as $result) {
			if ($result['result'] !== DestructionService::RESULT_DESTROYED) {
				return self::FAILURE;
			}
		}
		return self::SUCCESS;
	}
}
