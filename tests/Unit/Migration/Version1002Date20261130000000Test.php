<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Migration;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use OCA\ArchiefMeta\Migration\Version1002Date20261130000000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class Version1002Date20261130000000Test extends TestCase {
	private function migrate(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version1002Date20261130000000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);
	}

	public function testCreatesTheLookupTableWithUniqueRecordAndFileIds(): void {
		$columns = [];
		$indexes = [];
		$table = $this->createMock(Table::class);
		$column = $this->createMock(Column::class);
		$table->method('addColumn')->willReturnCallback(function (string $name) use (&$columns, $column): Column {
			$columns[] = $name;
			return $column;
		});
		$table->method('addUniqueIndex')->willReturnCallback(function (array $cols, string $name) use (&$indexes, $table) {
			$indexes[$name] = $cols;
			return $table;
		});
		$table->expects($this->once())->method('setPrimaryKey')->with(['id']);
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('archiefmeta_record')->willReturn(false);
		$schema->expects($this->once())->method('createTable')->with('archiefmeta_record')->willReturn($table);

		$this->assertSame($schema, $this->migrate($schema));
		$this->assertSame(['id', 'record_id', 'file_id', 'storage_id', 'path', 'carrier', 'tag_state', 'state', 'copied_from', 'relinked_from', 'relinked_at', 'created_at', 'updated_at'], $columns);
		$this->assertSame(['archiefmeta_record_rid' => ['record_id'], 'archiefmeta_record_fid' => ['file_id']], $indexes);
	}

	public function testDoesNothingWhenTheTableExists(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(true);
		$schema->expects($this->never())->method('createTable');

		$this->assertNull($this->migrate($schema));
	}
}
