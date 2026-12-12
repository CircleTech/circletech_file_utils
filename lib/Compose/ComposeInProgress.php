<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Compose;

/**
 * The file a compose is about to replace, while its "before write" hooks run, when the administrator switched
 * versions for compose off. One instance per request (the app's container shares it).
 */
final class ComposeInProgress {
	private ?int $declineVersionOf = null;

	public function declineVersionOf(?int $fileId): void {
		$this->declineVersionOf = $fileId;
	}

	public function declinesVersionOf(?int $fileId): bool {
		return $fileId !== null && $fileId === $this->declineVersionOf;
	}
}
