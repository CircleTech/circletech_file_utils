<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Compose;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The part files of composes that started, so that one left by a request that died (a killed PHP process, a
 * server restart) is found and removed. A compose that ends, well or not, removes its own part file and row; a row
 * stays when its part file could not be removed, for the sweep to try again.
 */
class PartFileLedger {
	public const TABLE = 'cfu_compose_parts';

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @param string $path the part file in the user's files, as the user's file view names it
	 * @param string $target the file the part file is to replace, named the same way
	 */
	public function add(string $userId, string $path, string $target, int $now): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)->values([
			'user_id' => $qb->createNamedParameter($userId),
			'path' => $qb->createNamedParameter($path),
			'target' => $qb->createNamedParameter($target),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return $qb->getLastInsertId();
	}

	public function remove(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** @return list<array{id: int, user_id: string, path: string, target: string, created_at: int}> rows started before $time */
	public function startedBefore(int $time, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('id', 'user_id', 'path', 'target', 'created_at')->from(self::TABLE)
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT)))
			->orderBy('id')->setMaxResults($limit)->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = ['id' => (int)$row['id'], 'user_id' => (string)$row['user_id'], 'path' => (string)$row['path'], 'target' => (string)($row['target'] ?? ''), 'created_at' => (int)$row['created_at']];
		}
		$result->closeCursor();
		return $rows;
	}
}
