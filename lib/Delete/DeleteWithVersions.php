<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\IHomeStorage;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IUser;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;

/**
 * Deletes a file together with its versions and previews, and overwrites on the server's own disk what they held.
 *
 * Nextcloud deletes the file itself, so that shares, the file cache and other apps see an ordinary deletion. Before
 * it, every copy gets a hidden link (HiddenLinks); once the file is verified gone, the copies are overwritten through
 * their links. A copy that cannot get a link is deleted only, and the answer says why. Nothing is overwritten while
 * the file, or anything else on the disk, still names it.
 */
class DeleteWithVersions {
	/** seconds for overwriting in one request; the hourly job does the rest */
	public const MAX_SECONDS = 25;

	public function __construct(
		private CopyStore $store,
		private HiddenLinks $links,
		private PendingCopies $pending,
		private CopyFinisher $finisher,
		private DeleteInProgress $inProgress,
		private ILockingProvider $locking,
		private IFileAccess $fileAccess,
		private IConfig $config,
		private IRootFolder $rootFolder,
		private IEventDispatcher $dispatcher,
		private LoggerInterface $logger,
	) {
	}

	/** The lock that a run and the hourly job hold while they work on one file. */
	public static function slot(int $fileId): string {
		return Application::APP_ID . '/delete/' . $fileId;
	}

	/** @throws DeleteRefused when the file was not deleted */
	public function delete(IUser $user, File $file): DeleteRun {
		return $this->run($this->start($user, $file), $file->delete(...));
	}

	/** @throws DeleteRefused when the file was not deleted; it is still in the trash or was restored */
	public function deleteTrashed(IUser $user, TrashedFile $trashed): DeleteRun {
		return $this->run($this->startTrashed($user, $trashed), $trashed->remove);
	}

	/** @param \Closure(): void $delete Nextcloud's own deletion of the file */
	private function run(DeleteRun $run, \Closure $delete): DeleteRun {
		// without file locks, neither the slot below nor Nextcloud keeps anybody from the file meanwhile
		if (!$this->config->getSystemValueBool('filelocking.enabled', true)) {
			throw new DeleteRefused(DeleteRefused::LOCKING);
		}
		$slot = self::slot($run->fileId);
		try {
			$this->locking->acquireLock($slot, ILockingProvider::LOCK_EXCLUSIVE, 'delete with versions, file ' . $run->fileId);
		} catch (LockedException $e) {
			throw new DeleteRefused(DeleteRefused::BUSY, $e);
		}
		// a client that gives up does not stop a run halfway
		$aborts = ignore_user_abort(true);
		try {
			try {
				// before anything is deleted: a request that dies must leave a line, too
				$this->audit('Run %s: "%s" asks to delete the file with id "%s" with "Delete with versions and previews": "%s"', [$run->id, $run->userId, (string)$run->fileId, self::place($run)]);
				$this->prepare($run);
			} catch (\Throwable $e) {
				$this->undo($run);
				$refused = DeleteRefused::from($e);
				if ($refused->reason === DeleteRefused::NOT_PREPARED) {
					$this->logger->error('A file was not deleted with its versions, because its copies could not be prepared', $this->context($run) + ['exception' => $e]);
				}
				throw $refused;
			}
			$this->deleteThroughNextcloud($run, $delete);
			$this->finishCopies($run);
			return $run;
		} catch (DeleteRefused $e) {
			$e->versionsDeleted = $run->lostVersions;
			$e->keyMissing = $run->keyMissing;
			match (true) {
				$e->reason === DeleteRefused::UNKNOWN => $this->audit('Run %s: what became of the file is not known; versions and previews may be left', [$run->id]),
				$run->lost > 0 => $this->audit('Run %s: the file was not deleted, but %s of its copies, which nothing else had any more, are deleted, and overwritten where possible', [$run->id, (string)$run->lost]),
				default => $this->audit('Run %s: the file was not deleted', [$run->id]),
			};
			throw $e;
		} finally {
			ignore_user_abort((bool)$aborts);
			$this->locking->releaseLock($slot, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** Where the file was, for the audit log. */
	private static function place(DeleteRun $run): string {
		return $run->trashed === null ? $run->path : $run->trashed->origin . ' (in the trash)';
	}

	/**
	 * Links every copy that has no link yet. The listener calls it once more in the deletion, under Nextcloud's lock on
	 * the file: a version or a preview may have been made meanwhile, or the file replaced. (Not for a file in the trash:
	 * Nextcloud announces no deletion there. Its name holds the second it was deleted, and startTrashed() waits until
	 * that is over, so no other file takes its place.)
	 *
	 * @throws \Throwable when a copy could not be found or linked
	 */
	public function prepare(DeleteRun $run): void {
		clearstatcache();
		// what follows goes by the file's path, so it has to be this file that is there
		if ($run->storage->getCache()->getId($run->internal) !== $run->fileId) {
			throw new DeleteRefused(DeleteRefused::CHANGED);
		}
		$run->left = [];
		foreach ($this->pending->ofFile($run->fileId) as $old) {
			$run->left[$old->link] = $old;
		}
		if ($run->copies === []) {
			$this->take($run, $run->file);
		} elseif ($run->file->inode !== 0 && @fileinode((string)$run->file->path) !== $run->file->inode) {
			throw new DeleteRefused(DeleteRefused::CHANGED);
		}
		$versions = match (true) {
			$run->teamFolder !== null => $this->store->teamVersions($run),
			$run->trashed !== null => $this->store->trashedVersions($run, $run->trashed),
			default => $this->store->homeVersions($run),
		};
		foreach ($versions as $copy) {
			$this->take($run, $copy);
		}
		foreach ($this->store->keys($run) as $copy) {
			$this->take($run, $copy);
		}
		foreach ($this->store->editorStates($run) as $copy) {
			$this->take($run, $copy);
		}
		$this->takePreviews($run);
	}

	private function start(IUser $user, File $file): DeleteRun {
		$mount = $file->getMountPoint();
		$type = $mount->getMountType();
		$home = $type === '' && $file->getStorage()->instanceOfStorage(IHomeStorage::class);
		$external = $type === 'external' || $type === 'external-session';
		if (!$home && !$external && $type !== 'group') {
			throw new DeleteRefused($type === 'shared' ? DeleteRefused::SHARED : DeleteRefused::UNSUPPORTED);
		}
		if (!$file->isDeletable()) {
			throw new DeleteRefused(DeleteRefused::NOT_DELETABLE);
		}
		if (self::isEndToEnd($file)) {
			throw new DeleteRefused(DeleteRefused::END_TO_END);
		}
		$teamFolder = null;
		if ($type === 'group') {
			if (!method_exists($mount, 'getFolderId')) {
				throw new DeleteRefused(DeleteRefused::UNSUPPORTED);
			}
			$teamFolder = (int)$mount->getFolderId();
		}
		$path = $this->rootFolder->getUserFolder($user->getUID())->getRelativePath($file->getPath());
		if ($path === null) {
			throw new DeleteRefused(DeleteRefused::UNSUPPORTED);
		}
		$record = $this->fileAccess->getByFileId((int)$file->getId()) ?? throw new DeleteRefused(DeleteRefused::NOT_FOUND);
		return new DeleteRun(bin2hex(random_bytes(16)), $user->getUID(), (int)$file->getId(), $file->getStorage(), $file->getInternalPath(),
			$file->getPath(), $record, ltrim($path, '/'), $teamFolder, $this->store->file($file, $external ? Copy::STORAGE : ''));
	}

	private function startTrashed(IUser $user, TrashedFile $trashed): DeleteRun {
		// until the second of its deletion is over, another file of the same name can take its place in the trash
		for ($i = 0; $i < 25 && time() <= $trashed->time && time() > $trashed->time - 2; $i++) {
			usleep(100_000);
		}
		$file = $trashed->file;
		$record = $this->fileAccess->getByFileId((int)$file->getId()) ?? throw new DeleteRefused(DeleteRefused::NOT_FOUND);
		return new DeleteRun(bin2hex(random_bytes(16)), $user->getUID(), (int)$file->getId(), $file->getStorage(), $file->getInternalPath(),
			$file->getPath(), $record, '', $trashed->teamFolder, $this->store->file($file, ''), $trashed);
	}

	/** Whether a folder above the file, up to the user's own files, is end-to-end encrypted. */
	private static function isEndToEnd(File $file): bool {
		for ($folder = $file->getParent(); substr_count(rtrim($folder->getPath(), '/'), '/') >= 2; $folder = $folder->getParent()) {
			if ($folder->isEncrypted()) {
				return true;
			}
		}
		return false;
	}

	private function takePreviews(DeleteRun $run): void {
		foreach ([...array_column($run->copies, 'fileId'), $run->trashed?->formerId ?? 0] as $id) {
			if ($id !== 0) {
				foreach ($this->store->previews($id, $run->copies) as $preview) {
					$this->take($run, $preview);
				}
			}
		}
	}

	/** Notes the copy and makes its hidden link, unless the run has it already. */
	private function take(DeleteRun $run, Copy $copy): void {
		if (isset($run->copies[$copy->key()])) {
			return;
		}
		$run->copies[$copy->key()] = $copy;
		clearstatcache();
		$copy->inode = $copy->path === null ? 0 : (int)@fileinode($copy->path);
		if ($copy->only !== '' || $copy->path === null) {
			return;
		}
		$plan = $this->links->plan($copy->path, $copy->folder);
		if (is_string($plan)) {
			$copy->only = $plan;
			return;
		}
		foreach ($run->copies as $key => $same) {
			if ($same->pending?->link === $plan['link']) {
				// a version that was renamed since the first look: one copy, under its new name
				unset($run->copies[$key]);
			}
		}
		// the row first: a link without one would never be found again
		$old = $run->left[$plan['link']] ?? null;
		if ($old !== null) {
			$this->pending->takeOver($old, $run->id, $run->userId, $copy->kind, $copy->ref, $run->place(), $run->deleted);
		}
		$copy->pending = $old ?? $this->pending->add($run->id, $run->userId, $run->fileId, $copy->kind, $copy->ref, $run->place(), $plan['link'], $plan['inode'], $run->deleted);
		if (!$plan['made']) {
			$copy->only = $this->links->make($copy->path, $plan['link'], $plan['inode']);
			if ($copy->only !== '') {
				$this->pending->remove($copy->pending);
				$copy->pending = null;
			}
		}
	}

	/** @throws DeleteRefused when the file was not deleted; its copies have no hidden links then, but see UNKNOWN */
	private function deleteThroughNextcloud(DeleteRun $run, \Closure $delete): void {
		$error = null;
		$run->trashed === null ? $this->inProgress->start($run) : $run->seen = true;
		try {
			$delete();
		} catch (\Throwable $e) {
			$error = $e;
		} finally {
			$this->inProgress->end();
		}
		try {
			$record = $this->fileAccess->getByFileId($run->fileId);
			$gone = $this->isGone($run, $record);
		} catch (\Throwable $e) {
			// the hidden links and their rows stay: the hourly job looks again
			$this->logger->error('Nextcloud\'s delete ran, but whether the file is gone could not be found out', $this->context($run) + ['exception' => $e]);
			throw new DeleteRefused(DeleteRefused::UNKNOWN, $e);
		}
		if ($gone) {
			$run->deleted = true;
			try {
				$this->pending->markDeleted($run->id);
			} catch (\Throwable $e) {
				$this->logger->warning('The deletion of a file could not be noted; the hourly job finds it out', $this->context($run) + ['exception' => $e]);
			}
			foreach ($run->copies as $copy) {
				if ($copy->pending !== null) {
					$copy->pending->deleted = true;
				}
			}
			if ($error !== null) {
				$this->logger->warning('A file was deleted with its versions, but Nextcloud reported an error', $this->context($run) + ['exception' => $error]);
			}
			return;
		}
		$this->undo($run);
		if ($run->refused !== null) {
			throw $run->refused;
		}
		if ($record === null && $error === null && !$run->seen) {
			// Nextcloud deleted it and did not say so before: nobody looked whether it was this file, with all its copies
			$this->logger->error('Nextcloud deleted a file without announcing it to the app; its versions and previews may be left', $this->context($run));
			throw new DeleteRefused(DeleteRefused::UNKNOWN);
		}
		throw new DeleteRefused(match (true) {
			$record === null => DeleteRefused::NOT_FOUND,
			!$run->storage->file_exists($run->internal) => DeleteRefused::MOVED,
			$error instanceof LockedException => DeleteRefused::LOCKED,
			$error instanceof NotPermittedException => DeleteRefused::NOT_DELETABLE,
			default => DeleteRefused::STOPPED,
		}, $error);
	}

	/**
	 * Whether Nextcloud has deleted the file. Looked at, not taken from the call: an exception may come after the file
	 * is gone, and a deletion that another app stopped gives none.
	 *
	 * @param ?ICacheEntry $record what Nextcloud's file cache has of the file now
	 */
	private function isGone(DeleteRun $run, ?ICacheEntry $record): bool {
		if (!$run->seen || $run->refused !== null) {
			return false; // whatever happened, this run did not delete this file
		}
		if ($record === null) {
			if ($this->store->isThere($run->place())) {
				throw new \RuntimeException('Nextcloud has no record of the file any more, but the file is at its place');
			}
			return true; // the record goes with the file; a move, also one to the trash, keeps it
		}
		// Deleted, and only its record stayed: that names the old place still, and nothing is there. A move to another
		// storage copies the file and takes the record along. The hidden link alone would not do: an upload that replaces
		// the file leaves it as the only name, too.
		if ($record->getStorageId() !== $run->record->getStorageId() || $record->getPath() !== $run->record->getPath() || $run->storage->file_exists($run->internal)) {
			return false;
		}
		if ($run->file->pending === null) {
			throw new \RuntimeException('the file is not at its place, and without a hidden link nothing tells whether it was deleted or is being moved');
		}
		return $this->links->names($run->file->pending->link) === 1;
	}

	/** The file was not deleted: its copies lose their hidden links. */
	private function undo(DeleteRun $run): void {
		$deadline = hrtime(true) / 1e9 + self::MAX_SECONDS;
		foreach (Copy::keysFirst($run->copies) as $copy) {
			if ($copy->pending === null) {
				continue; // without a link, nothing tells a deleted version from one that moved with its file
			}
			if ($run->keyMissing && $copy->kind === Copy::FILE) {
				continue; // the hourly job puts the key back, and this link tells it whether the file is still there
			}
			$result = $this->finisher->release($copy->pending, $deadline);
			if ($result === CopyFinisher::MISSING) {
				$run->keyMissing = true;
			} elseif ($result === CopyFinisher::LEFT) {
				// the hourly job finds the file still there and removes the link
				$this->logger->warning('A hidden link could not be removed', $this->context($run) + ['link' => $copy->pending->link]);
			} elseif ($result !== CopyFinisher::KEPT) {
				$run->lost++;
				$run->lostVersions += $copy->kind === Copy::VERSION ? 1 : 0;
			}
			$copy->pending = null;
		}
	}

	private function finishCopies(DeleteRun $run): void {
		try {
			// made while the file was being deleted; by file id only: another file may be at its path by now
			$this->takePreviews($run);
		} catch (\Throwable $e) {
			$this->logger->warning('Previews of a deleted file may be left for Nextcloud\'s own clean-up', $this->context($run) + ['exception' => $e]);
		}
		$deadline = hrtime(true) / 1e9 + self::MAX_SECONDS;
		foreach (Copy::keysFirst($run->copies) as $copy) {
			if ($copy->pending !== null) {
				try {
					$done = $this->finisher->finish($copy->pending, $deadline);
				} catch (\Throwable $e) {
					// such as a database that does not answer: the row is still there
					$this->logger->warning('A copy of a deleted file is left to the hourly job', $this->context($run) + ['copy' => $copy->key(), 'exception' => $e]);
					$done = ['result' => CopyFinisher::PENDING, 'reason' => ''];
				}
				$copy->result = $done['result'];
				$copy->only = $done['reason'];
				continue;
			}
			$copy->result = CopyFinisher::DELETED;
			if ($copy->kind !== Copy::FILE) {
				try {
					if (!$this->store->removeName($copy->ref, $copy->inode)) {
						$copy->result = CopyFinisher::LEFT;
						$copy->only = Copy::IN_USE;
						$this->logger->warning('A key of a deleted file stays, because the place of its file is not known or another file is there', $this->context($run) + ['copy' => $copy->key()]);
					}
				} catch (\Throwable $e) {
					$copy->result = CopyFinisher::LEFT;
					$this->logger->warning('A copy of a deleted file could not be deleted', $this->context($run) + ['copy' => $copy->key(), 'exception' => $e]);
				}
			}
		}
		$count = static fn (string $result): string => (string)count(array_filter($run->copies, static fn (Copy $copy): bool => $copy->result === $result));
		$this->audit('Run %s: the file is deleted; %s copies overwritten, %s deleted without overwriting, %s waiting to be overwritten, %s not deleted', [
			$run->id, $count(CopyFinisher::OVERWRITTEN), $count(CopyFinisher::DELETED), $count(CopyFinisher::PENDING), $count(CopyFinisher::LEFT),
		]);
	}

	/** @param list<string> $parameters */
	private function audit(string $message, array $parameters): void {
		$this->dispatcher->dispatchTyped(new CriticalActionPerformedEvent($message, $parameters));
	}

	/** @return array<string, mixed> */
	private function context(DeleteRun $run): array {
		return ['app' => Application::APP_ID, 'user' => $run->userId, 'fileId' => $run->fileId, 'run' => $run->id];
	}
}
