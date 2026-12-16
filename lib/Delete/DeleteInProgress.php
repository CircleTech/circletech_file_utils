<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

/** The run whose file this request is deleting at the moment, for the listener of Nextcloud's events. */
class DeleteInProgress {
	private ?DeleteRun $run = null;

	public function start(DeleteRun $run): void {
		$this->run = $run;
	}

	public function end(): void {
		$this->run = null;
	}

	/**
	 * The run when it deletes what is at this path: its file, or another one that has taken its place, which the caller
	 * has to find out. Other files that go with it, such as a Live Photo's video, are not ours.
	 */
	public function at(string $path): ?DeleteRun {
		return $this->run?->path === $path ? $this->run : null;
	}

	/** Whether this is the file that the run was seen to delete. */
	public function deletes(?int $fileId): bool {
		return $this->run !== null && $this->run->seen && $this->run->fileId === $fileId;
	}
}
