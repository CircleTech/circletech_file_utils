<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

use OCA\CircleTechFileUtils\AppInfo\Application;
use Psr\Log\LoggerInterface;

/**
 * Finishes the copies of a file that Nextcloud has deleted: removes the name a copy may still have, overwrites it
 * through its hidden link, removes the link. For the request, the hourly job and the deletion of an account.
 */
class CopyFinisher {
	public const OVERWRITTEN = 'overwritten';
	/** deleted, not overwritten */
	public const DELETED = 'deleted';
	/** waits for the hourly job */
	public const PENDING = 'pending';
	/** could not be deleted */
	public const LEFT = 'left';
	/** release() only: it has its own name and stays */
	public const KEPT = 'kept';
	/** release() only: a key that Nextcloud deleted, while its file stayed, and that could not be put back */
	public const MISSING = 'missing';

	/** why a copy was deleted only: its hidden link was gone */
	public const LINK_GONE = 'link-gone';
	/** what failed, in the row: its name could not be removed, it could not be opened or written */
	public const ERROR_NAME = 'name';
	public const ERROR_WRITE = 'write';
	/** its hidden folder is missing or cannot be read */
	public const ERROR_READ = 'read';
	/** a key whose file was not deleted could not be put back */
	public const ERROR_KEY = 'key';
	/** after so many failures in a row a copy counts as failed: the settings page names it, the job goes on trying */
	public const FAILED_AFTER = 3;

	public function __construct(
		private HiddenLinks $links,
		private PendingCopies $pending,
		private CopyStore $store,
		private LoggerInterface $logger,
	) {
	}

	/** @return array{result: string, reason: string} a constant of this class, and why it is not OVERWRITTEN */
	public function finish(PendingCopy $copy, float $deadline): array {
		$names = $this->links->names($copy->link);
		if ($names === null) {
			return $this->failed($copy, self::ERROR_READ, $copy->written, 'the hidden folder is missing or cannot be read');
		}
		if ($names > 1 && $copy->kind !== Copy::FILE) {
			try {
				$gone = $this->store->removeName($copy->ref, $copy->inode);
			} catch (\Throwable $e) {
				return $this->failed($copy, self::ERROR_NAME, $copy->written, $e->getMessage(), $e);
			}
			if (!$gone) {
				$this->logger->warning('A key of a file that {user} deleted stays, because another file is at the place of its file and may need it', $this->context($copy) + ['copy' => implode(' ', $copy->ref)]);
				return $this->drop($copy)
					? ['result' => self::LEFT, 'reason' => Copy::IN_USE]
					: $this->failed($copy, self::ERROR_WRITE, $copy->written, 'cannot remove the hidden link');
			}
		}
		$done = $this->links->overwrite($copy->link, $copy->written, $deadline);
		switch ($done['state']) {
			case HiddenLinks::DONE:
				$this->pending->remove($copy);
				return ['result' => self::OVERWRITTEN, 'reason' => ''];
			case HiddenLinks::MORE:
				$this->pending->progress($copy, $done['written'], '');
				return ['result' => self::PENDING, 'reason' => ''];
			case HiddenLinks::FAILED:
				return $this->failed($copy, self::ERROR_WRITE, $done['written'], $done['error']);
			case HiddenLinks::GONE:
				$this->logger->warning('The hidden link {link} of a file that {user} deleted is gone; whether the copy was overwritten is not known', $this->context($copy));
				$this->pending->remove($copy);
				return ['result' => self::DELETED, 'reason' => self::LINK_GONE];
			default:
				// OTHER_NAME: somebody may need the file, such as one restored meanwhile
				$this->logger->warning('A copy of a file that {user} deleted has another name on the disk, possibly because it was restored; it was not overwritten', $this->context($copy));
				return $this->drop($copy)
					? ['result' => self::DELETED, 'reason' => HiddenLinks::OTHER_NAME]
					: $this->failed($copy, self::ERROR_WRITE, $copy->written, 'cannot remove the hidden link');
		}
	}

	/**
	 * For a copy of a file that was not deleted: takes the hidden link off. A link that is the copy's only name holds
	 * what a newer upload, an expired version or a deletion by somebody else has left: nobody can reach that any more,
	 * so it is overwritten as the user asked. But a key that Nextcloud has deleted while its file stayed goes back.
	 *
	 * @return string KEPT; LEFT when the link could not be removed; MISSING; else what became of a copy without another name
	 */
	public function release(PendingCopy $copy, float $deadline): string {
		$names = $this->links->names($copy->link);
		if ($names === 1 && $copy->kind === Copy::KEY && !$copy->deleted) {
			try {
				$file = array_filter($this->pending->ofRun($copy->runId), static fn (PendingCopy $other): bool => $other->kind === Copy::FILE);
				$place = $this->store->missingKey($copy, $file === [] ? null : $this->links->names(reset($file)->link));
				if ($place !== null && !$this->links->putBack($copy->link, $place)) {
					throw new \RuntimeException('cannot put the key of a file back');
				}
				$names = $place === null ? 1 : 2;
			} catch (\Throwable $e) {
				// every time, not only the first: nobody can open the file until it succeeds
				$this->logger->error('The encryption key of a file that was not deleted could not be put back; nobody can open the file until it is. It was at {place} and is kept at {link}, and the hourly job tries again: {error}',
					$this->context($copy) + ['place' => $copy->ref[1], 'error' => $e->getMessage(), 'exception' => $e]);
				$this->pending->progress($copy, $copy->written, self::ERROR_KEY . ': ' . $e->getMessage());
				return self::MISSING;
			}
		}
		if ($names !== 1) {
			if ($this->drop($copy)) {
				return self::KEPT;
			}
			$this->pending->progress($copy, $copy->written, ($names === null ? self::ERROR_READ : self::ERROR_WRITE) . ': cannot remove the hidden link');
			return self::LEFT;
		}
		$this->pending->markCopyDeleted($copy);
		return $this->finish($copy, $deadline)['result'];
	}

	/** Removes the hidden link and its row, without overwriting. False when the link could not be removed. */
	public function drop(PendingCopy $copy): bool {
		if (!$this->links->remove($copy->link)) {
			return false;
		}
		$this->pending->remove($copy);
		return true;
	}

	/**
	 * Deletes a copy that could not be overwritten as it is: its name, when it still has one, and the hidden link. Only
	 * taken off the list are one whose hidden folder is missing or cannot be read, and one of a file that was not deleted.
	 *
	 * @return string DELETED, or LEFT when it was only taken off the list
	 * @throws \Throwable when its name or link could not be removed; the copy then stays as it is
	 */
	public function giveUp(PendingCopy $copy): string {
		$names = $this->links->names($copy->link);
		if ($names === null || !$copy->deleted) {
			$this->logger->warning('What {user} asked to delete is no longer listed, and not deleted; it is at {link} when that folder is there', $this->context($copy));
			$this->pending->remove($copy);
			return self::LEFT;
		}
		if ($copy->kind !== Copy::FILE && $names > 1) {
			$this->store->removeName($copy->ref, $copy->inode);
		}
		return $this->drop($copy) ? self::DELETED : throw new \RuntimeException('the hidden link could not be removed');
	}

	/** @return array{result: string, reason: string} */
	private function failed(PendingCopy $copy, string $code, int $written, string $error, ?\Throwable $e = null): array {
		$this->pending->progress($copy, $written, $code . ': ' . $error);
		// the first failure, and the one after which the settings page names the copy; not one an hour for ever
		if ($copy->attempts === 1 || $copy->attempts === self::FAILED_AFTER) {
			$this->logger->warning('A copy of a file that {user} deleted could not be overwritten, attempt {attempt}; it stays hidden and is tried again every hour: {error}', $this->context($copy) + ['attempt' => $copy->attempts, 'error' => $copy->error, 'exception' => $e]);
		}
		return ['result' => self::PENDING, 'reason' => $code];
	}

	/** @return array<string, mixed> */
	private function context(PendingCopy $copy): array {
		return ['app' => Application::APP_ID, 'user' => $copy->userId, 'link' => $copy->link, 'kind' => $copy->kind, 'fileId' => $copy->fileId, 'run' => $copy->runId];
	}
}
