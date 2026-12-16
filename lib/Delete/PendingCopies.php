<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The hidden links, so that those of a request that died, ran out of time or failed are found and finished. A row is
 * written before its link is made and deleted after the link is gone.
 */
class PendingCopies {
	public const TABLE = 'cfu_delete_pending';
	private const COLUMNS = ['id', 'run_id', 'user_id', 'file_id', 'kind', 'ref', 'place', 'link', 'inode', 'deleted', 'written', 'attempts', 'error', 'created_at'];
	private const ERROR_MAX = 250;

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
	) {
	}

	/** @param list<string|int> $ref */
	public function add(string $runId, string $userId, int $fileId, string $kind, array $ref, FilePlace $place, string $link, int $inode, bool $deleted): PendingCopy {
		// One link, one row. A link is named by its file's inode: an older row with this one is of a run that died
		// before it made the link, the inode being used again by now, or of the same file under an earlier id.
		foreach ($this->ofInode($inode) as $old) {
			if ($old->link === $link) {
				$this->remove($old);
			}
		}
		$now = $this->time->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)->values([
			'run_id' => $qb->createNamedParameter($runId),
			'user_id' => $qb->createNamedParameter($userId),
			'file_id' => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
			'kind' => $qb->createNamedParameter($kind),
			'ref' => $qb->createNamedParameter(self::encode($ref)),
			'place' => $qb->createNamedParameter($place->toJson()),
			'link' => $qb->createNamedParameter($link),
			'inode' => $qb->createNamedParameter($inode, IQueryBuilder::PARAM_INT),
			'deleted' => $qb->createNamedParameter((int)$deleted, IQueryBuilder::PARAM_INT),
			'written' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'attempts' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return new PendingCopy($qb->getLastInsertId(), $runId, $userId, $fileId, $kind, $ref, $place, $link, $inode, $deleted, 0, 0, '', $now);
	}

	/**
	 * Gives a row that an earlier run left to this run, which found the same copy still there, as if it were new: the
	 * copy may have another name by now, and the hourly job has to leave it to this run.
	 *
	 * @param list<string|int> $ref
	 */
	public function takeOver(PendingCopy $copy, string $runId, string $userId, string $kind, array $ref, FilePlace $place, bool $deleted): void {
		$copy->runId = $runId;
		$copy->userId = $userId;
		$copy->kind = $kind;
		$copy->ref = $ref;
		$copy->place = $place;
		$copy->deleted = $deleted;
		$copy->written = 0;
		$copy->attempts = 0;
		$copy->error = '';
		$copy->createdAt = $this->time->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('run_id', $qb->createNamedParameter($runId))
			->set('user_id', $qb->createNamedParameter($userId))
			->set('kind', $qb->createNamedParameter($kind))
			->set('ref', $qb->createNamedParameter(self::encode($ref)))
			->set('place', $qb->createNamedParameter($place->toJson()))
			->set('deleted', $qb->createNamedParameter((int)$deleted, IQueryBuilder::PARAM_INT))
			->set('written', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('attempts', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('error', $qb->createNamedParameter(''))
			->set('created_at', $qb->createNamedParameter($copy->createdAt, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($copy->id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** Notes that Nextcloud has deleted the file of this run. */
	public function markDeleted(string $runId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)->set('deleted', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('run_id', $qb->createNamedParameter($runId)))->executeStatement();
	}

	/** Notes of one copy that nothing but its hidden link has it any more, whatever became of its file. */
	public function markCopyDeleted(PendingCopy $copy): void {
		$copy->deleted = true;
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)->set('deleted', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($copy->id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** Stores how far a copy is overwritten, and what failed ('': nothing, and the attempts start again). */
	public function progress(PendingCopy $copy, int $written, string $error): void {
		$copy->written = $written;
		$copy->attempts = $error === '' ? 0 : $copy->attempts + 1;
		$copy->error = mb_strcut($error, 0, self::ERROR_MAX);
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('written', $qb->createNamedParameter($copy->written, IQueryBuilder::PARAM_INT))
			->set('attempts', $qb->createNamedParameter($copy->attempts, IQueryBuilder::PARAM_INT))
			->set('error', $qb->createNamedParameter($copy->error))
			->set('tried_at', $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($copy->id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function remove(PendingCopy $copy): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)->where($qb->expr()->eq('id', $qb->createNamedParameter($copy->id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function get(int $id): ?PendingCopy {
		$qb = $this->select();
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->rows($qb)[0] ?? null;
	}

	/** @return list<PendingCopy> */
	public function ofFile(int $fileId): array {
		$qb = $this->select();
		$qb->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		return $this->rows($qb);
	}

	/** @return list<PendingCopy> */
	private function ofInode(int $inode): array {
		$qb = $this->select();
		$qb->where($qb->expr()->eq('inode', $qb->createNamedParameter($inode, IQueryBuilder::PARAM_INT)));
		return $this->rows($qb);
	}

	/** @return list<PendingCopy> */
	public function ofRun(string $runId): array {
		$qb = $this->select();
		$qb->where($qb->expr()->eq('run_id', $qb->createNamedParameter($runId)));
		return $this->rows($qb);
	}

	/** @return list<PendingCopy> */
	public function ofUser(string $userId): array {
		$qb = $this->select();
		$qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->rows($qb);
	}

	/** @return list<PendingCopy> oldest first: copies that are deleted, and those of a file still there that keep failing */
	public function oldest(int $limit): array {
		$qb = $this->select();
		$qb->where(self::waits($qb))->setMaxResults($limit);
		return $this->rows($qb);
	}

	/** How many of them there are. */
	public function count(): int {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select($qb->func()->count('*'))->from(self::TABLE)
			->where(self::waits($qb))->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	private static function waits(IQueryBuilder $qb): ICompositeExpression {
		return $qb->expr()->orX(
			$qb->expr()->eq('deleted', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)),
			$qb->expr()->gte('attempts', $qb->createNamedParameter(CopyFinisher::FAILED_AFTER, IQueryBuilder::PARAM_INT)),
		);
	}

	/**
	 * The runs with a row made before $time: those not tried yet, then those whose last try is the longest ago, so that
	 * neither a large file nor one that keeps failing holds up the others.
	 *
	 * @return list<array{run: string, file: int}>
	 */
	public function runsBefore(int $time, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('run_id', 'file_id')->selectAlias($qb->func()->min('id'), 'first_id')->selectAlias($qb->func()->min('tried_at'), 'last_try')
			->from(self::TABLE)
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT)))
			->groupBy('run_id', 'file_id')->orderBy('last_try')->addOrderBy('first_id')->setMaxResults($limit);
		$result = $qb->executeQuery();
		$runs = [];
		while (($row = $result->fetch()) !== false) {
			$runs[] = ['run' => (string)$row['run_id'], 'file' => (int)$row['file_id']];
		}
		$result->closeCursor();
		return $runs;
	}

	/** @param list<string|int> $ref */
	private static function encode(array $ref): string {
		return json_encode($ref, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	private function select(): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		return $qb->select(...self::COLUMNS)->from(self::TABLE)->orderBy('id');
	}

	/** @return list<PendingCopy> */
	private function rows(IQueryBuilder $qb): array {
		$result = $qb->executeQuery();
		$rows = [];
		while (($row = $result->fetch()) !== false) {
			$ref = json_decode((string)$row['ref'], true);
			$rows[] = new PendingCopy((int)$row['id'], (string)$row['run_id'], (string)$row['user_id'], (int)$row['file_id'], (string)$row['kind'],
				is_array($ref) ? array_values($ref) : [], FilePlace::fromJson((string)$row['place']), (string)$row['link'], (int)$row['inode'], (int)$row['deleted'] === 1,
				(int)$row['written'], (int)$row['attempts'], (string)($row['error'] ?? ''), (int)$row['created_at']);
		}
		$result->closeCursor();
		return $rows;
	}
}
