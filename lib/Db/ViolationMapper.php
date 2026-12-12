<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<Violation> */
class ViolationMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'cfu_violations', Violation::class);
	}

	/**
	 * @return list<Violation> newest first, since $time: rows that wait for the daily prune are not shown; with $before,
	 *                         only those made before it
	 */
	public function findPage(int $limit, int $offset, ?int $ruleId, ?string $userId, int $time, ?int $before = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->orderBy('id', 'DESC')->setMaxResults($limit)->setFirstResult($offset);
		$this->whereMatching($qb, $time, $ruleId, $before);
		if ($userId !== null) {
			$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		}
		return $this->findEntities($qb);
	}

	/** @return list<Violation> the rows no notification has covered yet, oldest first */
	public function findUnnotified(int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('notified', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('id')->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** @param list<int> $ids */
	public function markNotified(array $ids): void {
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->update($this->getTableName())->set('notified', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}

	/** @return array<int, int> rule id => how many reports it has since $time; a rule without any is left out */
	public function countByRule(int $time): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('rule_id')->selectAlias($qb->func()->count(), 'reports')->from($this->getTableName())
			->where($qb->expr()->gte('created_at', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT)))
			->groupBy('rule_id');
		$counts = [];
		$result = $qb->executeQuery();
		while (($row = $result->fetch()) !== false) {
			$counts[(int)$row['rule_id']] = (int)$row['reports'];
		}
		$result->closeCursor();
		return $counts;
	}

	/** @return array{count: int, maxId: int} the reports since $time that match: how many, and the highest id (0: none) */
	public function summary(int $time, ?int $ruleId, ?int $before): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('id'), 'reports')->selectAlias($qb->func()->max('id'), 'newest')->from($this->getTableName());
		$this->whereMatching($qb, $time, $ruleId, $before);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return ['count' => (int)($row['reports'] ?? 0), 'maxId' => (int)($row['newest'] ?? 0)];
	}

	/**
	 * The reports since $time that match and have an id up to $maxId, at most $limit of them.
	 *
	 * @return array{ids: list<int>, from: int, to: int, unnotified: int} their ids, the times the oldest and the newest
	 *                                                                    was made, and how many the hourly notification
	 *                                                                    job has not taken up yet (it marks them also when
	 *                                                                    notifications are switched off)
	 */
	public function findMatching(int $time, ?int $ruleId, ?int $before, int $maxId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		// in no order: more than $limit - 1 is all the caller needs to know, and an order could cost the index
		$qb->select('id', 'created_at', 'notified')->from($this->getTableName())->setMaxResults($limit);
		$this->whereMatching($qb, $time, $ruleId, $before);
		$qb->andWhere($qb->expr()->lte('id', $qb->createNamedParameter($maxId, IQueryBuilder::PARAM_INT)));
		$found = ['ids' => [], 'from' => 0, 'to' => 0, 'unnotified' => 0];
		$this->collect($qb, $found);
		return $found;
	}

	/**
	 * The reports among $ids that exist and were made since $time: those that wait for the daily prune are left to it,
	 * as they are to a deletion by criteria.
	 *
	 * @param list<int> $ids
	 * @return array{ids: list<int>, from: int, to: int, unnotified: int} as findMatching
	 */
	public function findIds(array $ids, int $time): array {
		$found = ['ids' => [], 'from' => 0, 'to' => 0, 'unnotified' => 0];
		foreach (array_chunk($ids, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'created_at', 'notified')->from($this->getTableName())
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT)));
			$this->collect($qb, $found);
		}
		return $found;
	}

	/**
	 * Deletes the reports with these ids, at most IQueryBuilder::MAX_IN_PARAMETERS of them: one statement.
	 *
	 * @param list<int> $ids
	 * @return int how many rows the statement deleted
	 */
	public function deleteIds(array $ids): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		return $qb->executeStatement();
	}

	/**
	 * The name of a rule as its newest report carries it (for a rule deleted since); null when it has no report. By
	 * time first, which the index on (rule_id, created_at) serves.
	 */
	public function newestRuleName(int $ruleId): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('rule_name')->from($this->getTableName())
			->where($qb->expr()->eq('rule_id', $qb->createNamedParameter($ruleId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults(1);
		$result = $qb->executeQuery();
		$name = $result->fetchOne();
		$result->closeCursor();
		return $name === false ? null : (string)$name;
	}

	/** The reports since $time, of the rule $ruleId (null: any), made before $before (null: any time). */
	private function whereMatching(IQueryBuilder $qb, int $time, ?int $ruleId, ?int $before): void {
		$qb->where($qb->expr()->gte('created_at', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT)));
		if ($ruleId !== null) {
			$qb->andWhere($qb->expr()->eq('rule_id', $qb->createNamedParameter($ruleId, IQueryBuilder::PARAM_INT)));
		}
		if ($before !== null) {
			$qb->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		}
	}

	/**
	 * Adds the rows of a query of id, created_at and notified to $found, one at a time: a deletion by criteria may
	 * cover many thousands of reports, and only their ids are kept.
	 *
	 * @param array{ids: list<int>, from: int, to: int, unnotified: int} $found
	 */
	private function collect(IQueryBuilder $qb, array &$found): void {
		$result = $qb->executeQuery();
		while (($row = $result->fetch()) !== false) {
			$found['ids'][] = (int)$row['id'];
			$created = (int)$row['created_at'];
			$found['from'] = count($found['ids']) === 1 ? $created : min($found['from'], $created);
			$found['to'] = max($found['to'], $created);
			if ((int)$row['notified'] === 0) {
				$found['unnotified']++;
			}
		}
		$result->closeCursor();
	}

	public function deleteOlderThan(int $time): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->where($qb->expr()->lt('created_at', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}
}
