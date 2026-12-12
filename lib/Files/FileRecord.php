<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Files;

use OCP\Files\File;
use OCP\Files\NotFoundException;

/** A file's record (size, ETag, mtime), read while the caller holds a lock on the file. */
final class FileRecord {
	/**
	 * Reads the record again, because the one the caller found may predate its lock.
	 *
	 * @throws NotFoundException when the file is gone from the record, or its path now holds another file
	 */
	public static function lookUp(File $file): File {
		$fresh = $file->getParent()->get($file->getName());
		if (!$fresh instanceof File || $fresh->getId() !== $file->getId()) {
			throw new NotFoundException('another node is now at ' . $file->getPath());
		}
		return $fresh;
	}

	/**
	 * The record, refreshed from the storage first when the storage reports another size than the record holds, as
	 * WebDAV GET does (apps/dav/lib/Connector/Sabre/File.php, get()). An overwrite that broke off leaves the old size
	 * and ETag in the record while the storage holds other bytes; without the refresh, a hash would be answered under
	 * an ETag that a download of the same moment does not report.
	 *
	 * Call it after the access check: the refresh writes Nextcloud's record of the file and its parent folders.
	 *
	 * A change that keeps the size is noticed only where Nextcloud's own change check notices it: every lookup of
	 * the file runs the storage's watcher under the administrator's `filesystem_check_changes` policy (never, by
	 * default). Checking the modification time here regardless would override that policy, and some storages report
	 * updates that did not happen (SMB for an mtime of 0, a federated share for its root). When the size changed
	 * within the same second as the recorded write, Nextcloud's scanner keeps the old ETag with the new size
	 * (lib/private/Files/Cache/Scanner.php). A storage that reports sizes from Nextcloud's own records (object
	 * storage) cannot show a difference at all.
	 *
	 * @throws ReadException GONE when the record lists the file but the storage does not have it
	 * @throws NotFoundException when the record changed under the refresh
	 */
	public static function refreshed(File $fresh): File {
		$storage = $fresh->getStorage();
		$internal = $fresh->getInternalPath();
		$onStorage = $storage->filesize($internal);
		if ($onStorage === false) {
			throw new ReadException(ReadException::GONE, 'the storage does not have ' . $fresh->getPath());
		}
		if ((int)$onStorage !== (int)$fresh->getSize()) {
			$storage->getUpdater()->update($internal);
			$fresh = self::lookUp($fresh);
		}
		return $fresh;
	}
}
