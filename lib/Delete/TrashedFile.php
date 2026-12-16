<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

use OCP\Files\File;

/** A file in the trash, on its own there, not inside a deleted folder. */
class TrashedFile {
	/**
	 * @param string $name its name in the trash without the ending ".d<time>"; Nextcloud shortens a very long one
	 * @param int $time when it was deleted
	 * @param ?int $teamFolder the id of the Team Folder whose trash it is in; null for the user's own
	 * @param ?int $formerId its id before it went to the trash, when it got another one there: a Team Folder with
	 *                       encryption copies the file. Its versions and previews have this id
	 * @param string $origin where it was, below the user's files
	 * @param \Closure(): void $remove deletes it from the trash, as Nextcloud does it
	 */
	public function __construct(
		public readonly File $file,
		public readonly string $name,
		public readonly int $time,
		public readonly ?int $teamFolder,
		public readonly ?int $formerId,
		public readonly string $origin,
		public readonly \Closure $remove,
	) {
	}
}
