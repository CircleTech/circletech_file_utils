<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

use OC\Files\Storage\Wrapper\Encryption;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Storage\IStorage;

/** One file being deleted with its copies, from the first look to the answer. */
class DeleteRun {
	/** @var array<string, Copy> by Copy::key() */
	public array $copies = [];
	/** @var array<string, PendingCopy> the rows that this and earlier runs have of this file, by their links */
	public array $left = [];
	/** Nextcloud was about to delete this very file, at its place and under its lock, and every copy had its link */
	public bool $seen = false;
	/** Nextcloud has deleted the file */
	public bool $deleted = false;
	/** copies overwritten, or waiting for it, although the file was not deleted: nothing else had them any more */
	public int $lost = 0;
	/** how many of them were versions */
	public int $lostVersions = 0;
	/** Nextcloud has deleted the file's key, and it could not be put back: nobody can open the file until it is */
	public bool $keyMissing = false;
	/** why the app itself stopped the deletion in Nextcloud's event; null when it did not */
	public ?DeleteRefused $refused = null;

	/**
	 * @param IStorage $storage where the file is; $internal is its path there
	 * @param string $path the file's full path in Nextcloud, by which the events name it
	 * @param ICacheEntry $record what Nextcloud's file cache had of it at the start
	 * @param string $versionsPath the file's path below the user's files, which its versions are named by
	 * @param ?int $teamFolder the id of the Team Folder the file is in; null for any other file
	 * @param ?TrashedFile $trashed the file in the trash, when it is there; then $versionsPath is not used
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $userId,
		public readonly int $fileId,
		public readonly IStorage $storage,
		public readonly string $internal,
		public readonly string $path,
		public readonly ICacheEntry $record,
		public readonly string $versionsPath,
		public readonly ?int $teamFolder,
		public readonly Copy $file,
		public readonly ?TrashedFile $trashed = null,
	) {
	}

	public function place(): FilePlace {
		return new FilePlace($this->record->getStorageId(), $this->record->getPath(), $this->file->path ?? '', $this->file->inode, $this->idChanges());
	}

	/**
	 * Whether versions and previews can be left that nothing connects with the file any more: Team Folders forgets the
	 * id that a file had before it went to the trash when the file is restored.
	 */
	public function versionsMayRemain(): bool {
		return $this->idChanges() || ($this->teamFolder !== null && array_filter($this->copies, static fn (Copy $copy): bool => $copy->kind === Copy::KEY) !== []);
	}

	/** With server-side encryption on, Nextcloud copies a file to a Team Folder's trash and back, and each copy has a new id. */
	private function idChanges(): bool {
		return $this->teamFolder !== null && $this->storage->instanceOfStorage(Encryption::class);
	}
}
