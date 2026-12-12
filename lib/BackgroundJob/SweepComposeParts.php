<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\BackgroundJob;

use OC\Files\View;
use OCA\CircleTechFileUtils\Compose\ComposePlugin;
use OCA\CircleTechFileUtils\Compose\PartFileLedger;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Once an hour: removes the part files of composes whose request died before it could remove them itself. A row
 * is taken for dead once it is older than the file lock's lifetime plus an hour, and while no compose of its user
 * runs. A part file that cannot be removed now is tried again at the next run; after a week its row is given up
 * with a warning that names the path. A part file whose target Nextcloud still lists but the storage no longer has is
 * kept and named in a warning: the request may have died in the move, after the old file was removed, and then the
 * part file holds the only copy. A target renamed or deleted through Nextcloud is no longer listed at its path.
 */
class SweepComposeParts extends TimedJob {
	private const BATCH = 500;
	private const GIVE_UP_AFTER = 7 * 24 * 3600;

	public function __construct(
		ITimeFactory $time,
		private PartFileLedger $ledger,
		private IRootFolder $rootFolder,
		private IUserManager $users,
		private ILockingProvider $locking,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		$ttl = max(0, $this->config->getSystemValueInt('filelocking.ttl', 3600));
		$now = $this->time->getTime();
		foreach ($this->ledger->startedBefore($now - $ttl - 3600, self::BATCH) as $row) {
			$context = ['path' => $row['path'], 'user' => $row['user_id']];
			$done = false;
			try {
				$done = $this->removePart($row['user_id'], $row['path'], $row['target']);
			} catch (\Throwable $e) {
				$this->logger->warning('Could not remove the part file {path} of a compose by {user}; tried again later', $context + ['exception' => $e]);
			}
			if ($done) {
				$this->ledger->remove($row['id']);
			} elseif ($row['created_at'] < $now - self::GIVE_UP_AFTER) {
				$this->logger->warning('Gave up removing the part file {path} of a compose by {user} that did not finish; remove it by hand if it is still there', $context);
				$this->ledger->remove($row['id']);
			}
		}
	}

	/** @return bool true when nothing is left to remove; false to try again at the next run */
	private function removePart(string $userId, string $path, string $target): bool {
		// only part files named as compose names them; anything else in the table is left alone
		if (preg_match('/\.ocTransferId\d+\.part\z/', $path) !== 1) {
			return true;
		}
		// a user back end that does not answer now is tried again
		if (!$this->users->userExists($userId)) {
			return false;
		}
		// a compose of this user that still runs holds this lock, and its part file is not left over
		$slot = ComposePlugin::userSlot($userId);
		try {
			$this->locking->acquireLock($slot, ILockingProvider::LOCK_EXCLUSIVE, 'compose sweep for user ' . $userId);
		} catch (LockedException) {
			return false;
		}
		try {
			$this->rootFolder->getUserFolder($userId); // sets up the user's file system
			$view = new View('/' . $userId . '/files');
			[$storage, $internal] = $view->resolvePath($path);
			if ($storage === null || !$storage->file_exists($internal)) {
				$this->logger->warning('The part file {path} of a compose by {user} that did not finish is no longer there; if its folder was renamed, deleted or unshared since, it may still be in that folder', ['path' => $path, 'user' => $userId]);
				return true;
			}
			if ($target !== '' && self::lostInMove($view, $target)) {
				$this->logger->warning('Kept the part file {path} of a compose by {user}: the file it was to replace, {target}, is gone, and the part file may hold its new content', ['path' => $path, 'user' => $userId, 'target' => $target]);
				return true;
			}
			if ($storage->unlink($internal)) { // part files never go to the trash bin
				$this->logger->info('Removed the part file {path} of a compose by {user} that did not finish', ['path' => $path, 'user' => $userId]);
				return true;
			}
			return !$storage->file_exists($internal);
		} finally {
			$this->locking->releaseLock($slot, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** Nextcloud still lists the file, but its storage no longer has it: what a move that died half way leaves. */
	private static function lostInMove(View $view, string $target): bool {
		[$storage, $internal] = $view->resolvePath($target);
		return $storage !== null && !$storage->file_exists($internal) && $storage->getCache()->inCache($internal);
	}
}
