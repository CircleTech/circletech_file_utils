<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

/** A row of the table of hidden links: a copy that waits to be overwritten. */
class PendingCopy {
	/** @param list<string|int> $ref */
	public function __construct(
		public readonly int $id,
		public string $runId,
		public string $userId,
		public readonly int $fileId,
		public string $kind,
		public array $ref,
		/** where the file itself was */
		public FilePlace $place,
		public readonly string $link,
		public readonly int $inode,
		/** whether Nextcloud has deleted the file this is a copy of */
		public bool $deleted,
		public int $written,
		public int $attempts,
		public string $error,
		public int $createdAt,
	) {
	}
}
