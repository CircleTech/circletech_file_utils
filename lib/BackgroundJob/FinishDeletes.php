<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\BackgroundJob;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Delete\Copy;
use OCA\CircleTechFileUtils\Delete\CopyFinisher;
use OCA\CircleTechFileUtils\Delete\CopyStore;
use OCA\CircleTechFileUtils\Delete\DeleteWithVersions;
use OCA\CircleTechFileUtils\Delete\HiddenLinks;
use OCA\CircleTechFileUtils\Delete\PendingCopies;
use OCA\CircleTechFileUtils\Delete\PendingCopy;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\IFileAccess;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;

/**
 * Once an hour: overwrites the copies of deleted files that a request left, because its time ran out, something
 * failed or it died. Of a file that was never deleted, it only removes the hidden links.
 */
class FinishDeletes extends TimedJob {
	/** a request may still work on younger ones; it holds the file's slot, too */
	private const MIN_AGE = 900;
	private const RUNS = 500;
	/** seconds for one run of the job: from the command line, and in a web request */
	private const SECONDS_CLI = 600;
	private const SECONDS_WEB = 20;

	public function __construct(
		ITimeFactory $time,
		private PendingCopies $pending,
		private CopyFinisher $finisher,
		private HiddenLinks $links,
		private CopyStore $store,
		private IFileAccess $fileAccess,
		private ILockingProvider $locking,
		private IEventDispatcher $dispatcher,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		$deadline = hrtime(true) / 1e9 + (PHP_SAPI === 'cli' ? self::SECONDS_CLI : self::SECONDS_WEB);
		foreach ($this->pending->runsBefore($this->time->getTime() - self::MIN_AGE, self::RUNS) as $run) {
			if (hrtime(true) / 1e9 >= $deadline) {
				return;
			}
			$slot = DeleteWithVersions::slot($run['file']);
			try {
				$this->locking->acquireLock($slot, ILockingProvider::LOCK_EXCLUSIVE, 'finish deletes, file ' . $run['file']);
			} catch (LockedException) {
				continue;
			}
			try {
				$this->finishRun($run['run'], $run['file'], $deadline);
			} catch (\Throwable $e) {
				$this->logger->warning('Could not finish the copies of a deleted file; tried again later', ['app' => Application::APP_ID, 'run' => $run['run'], 'fileId' => $run['file'], 'exception' => $e]);
			} finally {
				$this->locking->releaseLock($slot, ILockingProvider::LOCK_EXCLUSIVE);
			}
		}
	}

	private function finishRun(string $runId, int $fileId, float $deadline): void {
		$copies = $this->pending->ofRun($runId);
		if ($copies === []) {
			return;
		}
		$userId = $copies[0]->userId;
		$undecided = array_filter($copies, static fn (PendingCopy $copy): bool => !$copy->deleted);
		$left = 0;
		if ($undecided !== []) {
			if (!$this->wasDeleted($copies, $fileId)) {
				// the request died before Nextcloud deleted the file, or nothing proves that it did
				$this->release($undecided, $fileId, $deadline);
				$copies = array_diff_key($copies, $undecided);
				$undecided = [];
			}
			foreach ($undecided as $key => $copy) {
				if ($this->mayGo($copy)) {
					// one by one: a copy that stays, but whose link could not be removed, is looked at again next time
					$this->pending->markCopyDeleted($copy);
				} else {
					unset($copies[$key]);
					$left++;
				}
			}
		}
		$overwritten = 0;
		foreach (Copy::keysFirst($copies) as $copy) {
			$result = $this->finisher->finish($copy, $deadline)['result'];
			$overwritten += $result === CopyFinisher::OVERWRITTEN ? 1 : 0;
			$left += $result === CopyFinisher::LEFT ? 1 : 0;
		}
		if ($undecided !== [] || $overwritten > 0 || $left > 0) {
			// only the pass that established it says that the file is deleted; a later one may finish copies of a file that stayed
			$this->dispatcher->dispatchTyped(new CriticalActionPerformedEvent($undecided !== []
				? 'Run %s of "%s": the file with id "%s" is deleted; %s more copies overwritten, %s waiting to be overwritten, %s not deleted'
				: 'Run %s of "%s", file with id "%s": %s more copies overwritten, %s waiting to be overwritten, %s not deleted',
				[$runId, $userId, (string)$fileId, (string)$overwritten, (string)count($this->pending->ofRun($runId)), (string)$left]));
		}
	}

	/**
	 * Whether it is certain that Nextcloud has deleted the file of a run that died before it noted so. When it is not, the
	 * copies that still have their names keep them: they can belong to a file that somebody has or can restore. So it
	 * takes both: the file's hidden link is its only name, and Nextcloud has no record of the file, or only one of the
	 * place where nothing is any more. Not even that tells when a file gets another id in the trash.
	 *
	 * @param list<PendingCopy> $copies
	 */
	private function wasDeleted(array $copies, int $fileId): bool {
		foreach ($copies as $copy) {
			if ($copy->kind === Copy::FILE && !$copy->place->idChanges && $this->links->names($copy->link) === 1) {
				$record = $this->fileAccess->getByFileId($fileId);
				return $record === null || $this->store->isLost($copy->place, $record);
			}
		}
		return false;
	}

	/**
	 * Whether a copy of a file that seems to be deleted can go, too. A version or a key that still has its name keeps it,
	 * without the hidden link, when a file is at the place it belongs to: one restored or uploaded meanwhile.
	 */
	private function mayGo(PendingCopy $copy): bool {
		if ($copy->deleted || !in_array($copy->kind, [Copy::VERSION, Copy::KEY], true) || $this->links->names($copy->link) === 1
			|| (!$this->store->isOccupied($copy->place) && !$this->store->hasFile($copy->ref))) {
			return true;
		}
		$this->logger->warning('A version or a key of a file that {user} wanted to delete stays: a file is at its place', ['app' => Application::APP_ID, 'user' => $copy->userId, 'copy' => implode(' ', $copy->ref), 'run' => $copy->runId]);
		$this->finisher->drop($copy);
		return false;
	}

	/** @param non-empty-array<PendingCopy> $copies of a file that was not deleted, or that nothing proves deleted */
	private function release(array $copies, int $fileId, float $deadline): void {
		$first = reset($copies);
		$unknown = array_filter($copies, static fn (PendingCopy $copy): bool => $copy->attempts > 0) === [] && !$this->store->isThere($first->place) && $this->fileAccess->getByFileId($fileId) === null;
		$lost = 0;
		$keyMissing = false;
		foreach (Copy::keysFirst($copies) as $copy) {
			if ($keyMissing && $copy->kind === Copy::FILE) {
				continue; // its link tells the next time whether the file is still there
			}
			$result = $this->finisher->release($copy, $deadline);
			$keyMissing = $keyMissing || $result === CopyFinisher::MISSING;
			if ($result === CopyFinisher::LEFT) {
				// the first time, and when the settings page starts to show it; not one an hour for ever
				if ($copy->attempts === 1 || $copy->attempts === CopyFinisher::FAILED_AFTER) {
					$this->logger->warning('A hidden link of a file that was not deleted could not be removed', ['app' => Application::APP_ID, 'link' => $copy->link, 'user' => $copy->userId]);
				}
			} elseif ($result !== CopyFinisher::KEPT && $result !== CopyFinisher::MISSING) {
				$lost++;
			}
		}
		if ($unknown) {
			$this->logger->warning('A request to delete a file ended halfway, and what became of the file is not known; its versions and previews may be left', ['app' => Application::APP_ID, 'user' => $first->userId, 'fileId' => $fileId, 'run' => $first->runId, 'path' => $first->place->path]);
		}
		if ($unknown || $lost > 0) {
			$this->dispatcher->dispatchTyped(new CriticalActionPerformedEvent($unknown
				? 'Run %s of "%s": what became of the file with id "%s" is not known; versions and previews may be left; %s of its copies, which nothing else had any more, overwritten or waiting to be'
				: 'Run %s of "%s": the file with id "%s" was not deleted; %s of its copies, which nothing else had any more, overwritten or waiting to be',
				[$first->runId, $first->userId, (string)$fileId, (string)$lost]));
		}
	}
}
