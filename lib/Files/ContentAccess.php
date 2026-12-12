<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Files;

use OCP\Files\Node;
use OCP\Files\Storage\ISharedStorage;

/** Whether the user may read a file's bytes, as Nextcloud's WebDAV GET decides it. */
final class ContentAccess {
	/**
	 * A file received through a share whose download permission is off is readable only where the administrator
	 * allows viewing without download (the same rule as `apps/dav/lib/DAV/ViewOnlyPlugin.php`). Tails and range
	 * hashes would otherwise give out what the share hides.
	 */
	public static function canSeeContent(Node $node): bool {
		if (!$node->isReadable()) {
			return false;
		}
		$storage = $node->getStorage();
		if (!$storage->instanceOfStorage(ISharedStorage::class)) {
			return true;
		}
		/** @var ISharedStorage $storage */
		return $storage->getShare()->canSeeContent();
	}
}
