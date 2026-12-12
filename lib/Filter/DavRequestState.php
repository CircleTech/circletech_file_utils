<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

/**
 * Whether this request is served by WebDAV. The app's container builds one instance per request and gives it to
 * both the WebDAV plugin, which sets it, and the storage wrapper, which reads it when it refuses a file.
 */
final class DavRequestState {
	private bool $active = false;

	public function begin(): void {
		$this->active = true;
	}

	public function isActive(): bool {
		return $this->active;
	}
}
