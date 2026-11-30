<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Tests\Unit\Db;

use OCA\ArchiefMeta\Db\RecordLink;
use OCA\ArchiefMeta\Db\RecordLinkMapper;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class RecordLinkMapperTest extends TestCase {
	/** @var list<array{0: string, 1: mixed}> */
	private array $conditions = [];

	/**
	 * A mapper whose queries answer with the given rows, in order.
	 *
	 * @param list<array<string, mixed>|false> $rows
	 */
	private function mapper(array $rows, ?string &$table = null): RecordLinkMapper {
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnOnConsecutiveCalls(...$rows);
		$result->method('fetchOne')->willReturnCallback(static function () use ($rows) {
			$row = $rows[0] ?? false;
			return is_array($row) ? reset($row) : false;
		});

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturnCallback(function (string $column, mixed $value): string {
			$this->conditions[] = [$column, $value];
			return $column;
		});

		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'where', 'andWhere', 'setMaxResults'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('from')->willReturnCallback(function (string $from) use ($qb, &$table): IQueryBuilder {
			$table = $from;
			return $qb;
		});
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$qb->method('executeQuery')->willReturn($result);

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);
		return new RecordLinkMapper($db);
	}

	public function testFindsALinkByRecordIdOrFileId(): void {
		$row = ['id' => 1, 'record_id' => '019ad3f2-6a1b-7c3d-8e4f-0123456789ab', 'file_id' => 107, 'storage_id' => 4, 'path' => 'folderG/g1.txt', 'state' => 'linked'];

		$link = $this->mapper([$row, false], $table)->findByRecordId('019ad3f2-6a1b-7c3d-8e4f-0123456789ab');
		$this->assertInstanceOf(RecordLink::class, $link);
		$this->assertSame(107, $link->getFileId());
		$this->assertSame('archiefmeta_record', $table);

		$this->assertNull($this->mapper([false])->findByFileId(999));
		$this->assertContains(['file_id', 999], $this->conditions);
	}

	public function testFileCacheLookups(): void {
		$this->assertTrue($this->mapper([['fileid' => 111]], $table)->fileExists(111));
		$this->assertSame('filecache', $table);
		$this->assertFalse($this->mapper([false])->fileExists(107));

		$this->assertSame(111, $this->mapper([['fileid' => '111']])->fileIdAt(4, 'folderG/g1.txt'));
		$this->assertContains(['path_hash', md5('folderG/g1.txt')], $this->conditions);
		$this->assertContains(['storage', 4], $this->conditions);
		$this->assertNull($this->mapper([false])->fileIdAt(4, 'gone.txt'));

		$this->assertSame(['storage' => 4, 'path' => 'folderG/g1.txt'], $this->mapper([['storage' => '4', 'path' => 'folderG/g1.txt']])->locationOf(111));
		$this->assertNull($this->mapper([false])->locationOf(1));
	}
}
