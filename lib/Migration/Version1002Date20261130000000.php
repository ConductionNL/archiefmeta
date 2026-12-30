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
 * Creates the lookup table from durable record ID to the file that holds the record.
 */
class Version1002Date20261130000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('archiefmeta_record')) {
			return null;
		}

		$table = $schema->createTable('archiefmeta_record');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('record_id', Types::STRING, ['notnull' => true, 'length' => 36]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('storage_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
		$table->addColumn('path', Types::STRING, ['notnull' => false, 'length' => 4000]);
		$table->addColumn('carrier', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
		$table->addColumn('tag_state', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
		$table->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
		$table->addColumn('copied_from', Types::STRING, ['notnull' => false, 'length' => 36]);
		$table->addColumn('relinked_from', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('relinked_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
		$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['record_id'], 'archiefmeta_record_rid');
		$table->addUniqueIndex(['file_id'], 'archiefmeta_record_fid');

		return $schema;
	}
}
