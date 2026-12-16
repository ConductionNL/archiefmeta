<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Command;

use OCA\ArchiefMeta\Retention\DestructionService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ archiefmeta:destruction:list [--json]
 */
class DestructionList extends Command {
	public function __construct(
		private DestructionService $destruction,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('archiefmeta:destruction:list')
			->setDescription('List registered destruction decisions (read-only)')
			->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$rows = [];
		foreach ($this->destruction->list() as $decision) {
			$rows[] = [
				'reference' => $decision->getReference(),
				'decidedOn' => $decision->getDecidedOn(),
				'decidedBy' => $decision->getDecidedBy(),
				'recordIds' => $decision->recordIdList(),
				'registeredBy' => $decision->getRegisteredBy(),
				'registeredAt' => date(DATE_ATOM, $decision->getRegisteredAt()),
				'executedAt' => $decision->getExecutedAt() === null ? null : date(DATE_ATOM, $decision->getExecutedAt()),
				'result' => $decision->getResult() === null ? null : json_decode($decision->getResult(), true),
			];
		}
		if ($input->getOption('json')) {
			$output->writeln(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
			return self::SUCCESS;
		}
		foreach ($rows as $row) {
			$output->writeln(sprintf('%s  %s  %s  %d record(s)  %s', $row['reference'], $row['decidedOn'], $row['decidedBy'], count($row['recordIds']), $row['executedAt'] === null ? 'not carried out' : 'carried out ' . $row['executedAt']));
		}
		return self::SUCCESS;
	}
}
