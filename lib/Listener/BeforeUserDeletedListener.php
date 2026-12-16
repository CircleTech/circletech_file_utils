<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Listener;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Delete\Copy;
use OCA\CircleTechFileUtils\Delete\CopyFinisher;
use OCA\CircleTechFileUtils\Delete\DeleteWithVersions;
use OCA\CircleTechFileUtils\Delete\HiddenLinks;
use OCA\CircleTechFileUtils\Delete\PendingCopies;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUser;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * Before an account is deleted, and its home folder with it: overwrites the copies of deleted files that still wait in
 * that folder, as far as the time allows. After it: takes off the list what went with the folder. What waits elsewhere
 * stays with the hourly job.
 *
 * @template-implements IEventListener<BeforeUserDeletedEvent|UserDeletedEvent>
 */
class BeforeUserDeletedListener implements IEventListener {
	private const MAX_SECONDS = 60;

	/** @var array<string, string> the home folders of the accounts being deleted: Nextcloud tells them only before */
	private static array $homes = [];

	public function __construct(
		private PendingCopies $pending,
		private CopyFinisher $finisher,
		private HiddenLinks $links,
		private ILockingProvider $locking,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeUserDeletedEvent && !$event instanceof UserDeletedEvent) {
			return;
		}
		$user = $event->getUser();
		try {
			$event instanceof BeforeUserDeletedEvent ? $this->before($user) : $this->after($user);
		} catch (\Throwable $e) {
			// the account goes all the same
			$this->logger->warning('Copies of deleted files in the home folder of {user} may not be overwritten before it is deleted', ['app' => Application::APP_ID, 'user' => $user->getUID(), 'exception' => $e]);
		}
	}

	private function before(IUser $user): void {
		$uid = $user->getUID();
		$home = self::$homes[$uid] = rtrim($user->getHome(), '/') . '/';
		$deadline = hrtime(true) / 1e9 + self::MAX_SECONDS;
		$left = 0;
		foreach (Copy::keysFirst($this->pending->ofUser($uid)) as $copy) {
			// a copy that still has another name belongs to a file that was not deleted: it goes with the account
			if (!str_starts_with($copy->link, $home) || (!$copy->deleted && $this->links->names($copy->link) !== 1)) {
				continue;
			}
			$slot = DeleteWithVersions::slot($copy->fileId);
			try {
				$this->locking->acquireLock($slot, ILockingProvider::LOCK_EXCLUSIVE, 'account deleted, file ' . $copy->fileId);
			} catch (LockedException) {
				$left++; // a request or the hourly job is at it
				continue;
			}
			try {
				$left += $this->finisher->finish($copy, $deadline)['result'] === CopyFinisher::PENDING ? 1 : 0;
			} finally {
				$this->locking->releaseLock($slot, ILockingProvider::LOCK_EXCLUSIVE);
			}
		}
		if ($left > 0) {
			$this->logger->warning('{count} copies of files that {user} deleted were not overwritten completely before the account is deleted', ['app' => Application::APP_ID, 'user' => $uid, 'count' => $left]);
		}
	}

	private function after(IUser $user): void {
		$home = self::$homes[$user->getUID()] ?? null;
		unset(self::$homes[$user->getUID()]);
		foreach ($home === null ? [] : $this->pending->ofUser($user->getUID()) as $copy) {
			if (str_starts_with($copy->link, $home) && !is_dir($home)) {
				$this->pending->remove($copy);
			}
		}
	}
}
