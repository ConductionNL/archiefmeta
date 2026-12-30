<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Creates the table of registered destruction decisions.
 */
class Version1003Date20261216000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('archiefmeta_destruction')) {
			return null;
		}

		$table = $schema->createTable('archiefmeta_destruction');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('reference', Types::STRING, ['notnull' => true, 'length' => 191]);
		$table->addColumn('decided_on', Types::STRING, ['notnull' => true, 'length' => 10]);
		$table->addColumn('decided_by', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('record_ids', Types::TEXT, ['notnull' => true]);
		$table->addColumn('registered_by', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
		$table->addColumn('registered_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
		$table->addColumn('executed_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('result', Types::TEXT, ['notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['reference'], 'archiefmeta_destr_ref');

		return $schema;
	}
}
