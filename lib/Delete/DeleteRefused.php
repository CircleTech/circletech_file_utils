<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

/** Why a file was not deleted; nothing that anybody can still reach was overwritten. Only UNKNOWN leaves it open. */
class DeleteRefused extends \RuntimeException {
	public const NOT_FOUND = 'not-found';
	/** the server has file locking switched off: nothing would keep the file as it is meanwhile */
	public const LOCKING = 'locking';
	/** another run works on this file */
	public const BUSY = 'busy';
	/** the file is open or locked */
	public const LOCKED = 'locked';
	/** the file was replaced, renamed or moved meanwhile */
	public const CHANGED = 'changed';
	/** received through a share */
	public const SHARED = 'shared';
	public const FOLDER = 'folder';
	public const NOT_DELETABLE = 'not-deletable';
	/** a kind of folder whose copies the app does not know */
	public const UNSUPPORTED = 'unsupported';
	/** in an end-to-end encrypted folder, whose list of files only its clients can change */
	public const END_TO_END = 'end-to-end';
	/** a folder is named like a version of the file, see CopyStore::homeVersions and trashedVersions */
	public const NAME_CLASH = 'name-clash';
	/** a file in the trash whose name is so long that Nextcloud shortened it, or those of its versions */
	public const LONG_NAME = 'long-name';
	/** the copies could not be found or prepared */
	public const NOT_PREPARED = 'not-prepared';
	/** Nextcloud or another app stopped the deletion */
	public const STOPPED = 'stopped';
	/** Nextcloud moved the file, possibly to the trash */
	public const MOVED = 'moved';
	/** Nextcloud's delete ran, and what became of the file or its copies is not known */
	public const UNKNOWN = 'unknown';

	/** how many of the file's versions are gone all the same */
	public int $versionsDeleted = 0;
	/** the file is there, but its key is not: nobody can open it until the hourly job has put the key back */
	public bool $keyMissing = false;

	public function __construct(
		public readonly string $reason,
		?\Throwable $previous = null,
		/** for NAME_CLASH: the folder's name */
		public readonly string $name = '',
	) {
		parent::__construct($reason . ($previous === null ? '' : ': ' . $previous->getMessage()), 0, $previous);
	}

	/** Why the copies could not be prepared. */
	public static function from(\Throwable $e): self {
		return $e instanceof self ? $e : new self($e instanceof CannotLink && $e->replaced ? self::CHANGED : self::NOT_PREPARED, $e);
	}
}
