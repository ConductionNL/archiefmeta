<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Command;

use OCA\ArchiefMeta\Model\RecordId;
use OCA\ArchiefMeta\Service\RecordIdService;
use OCP\Files\IRootFolder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ archiefmeta:resolve <record-id> [--json]
 */
class Resolve extends Command {
	public function __construct(
		private RecordIdService $recordIds,
		private IRootFolder $rootFolder,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('archiefmeta:resolve')
			->setDescription('Find the file that currently holds a record ID')
			->addArgument('record-id', InputArgument::REQUIRED, 'The record ID (a UUID)')
			->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$recordId = (string)$input->getArgument('record-id');
		if (RecordId::normalise($recordId) === null) {
			$output->writeln('<error>Not a record ID: ' . $recordId . '</error>');
			return self::FAILURE;
		}
		$link = $this->recordIds->resolve($recordId);
		if ($link === null) {
			$output->writeln('<error>Unknown record ID ' . $recordId . '</error>');
			return self::FAILURE;
		}

		$linked = $link->getState() === RecordId::STATE_LINKED;
		$node = $linked ? $this->rootFolder->getFirstNodeById($link->getFileId()) : null;
		$data = [
			'recordId' => $link->getRecordId(),
			'state' => $link->getState(),
			'fileId' => $linked ? $link->getFileId() : null,
			'path' => $node?->getPath(),
			'storageId' => $link->getStorageId(),
			'internalPath' => $link->getPath(),
			'carrier' => $link->getCarrier(),
			'tagState' => $link->getTagState(),
			'copiedFrom' => $link->getCopiedFrom(),
			'relinkedFrom' => $link->getRelinkedFrom(),
			'relinkedAt' => $link->getRelinkedAt() === null ? null : date(DATE_ATOM, $link->getRelinkedAt()),
		];
		if ($input->getOption('json')) {
			$output->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		} else {
			foreach ($data as $key => $value) {
				$output->writeln(sprintf('%-13s %s', $key . ':', $value === null ? '-' : (string)$value));
			}
		}
		return $linked ? self::SUCCESS : self::FAILURE;
	}
}
