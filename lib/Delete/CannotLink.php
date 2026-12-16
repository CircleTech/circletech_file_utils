<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

/** A copy could not be prepared for overwriting, for a reason that may pass: nothing is deleted then. */
class CannotLink extends \RuntimeException {
	/** @param bool $replaced whether another file took the copy's place meanwhile */
	public function __construct(
		string $message,
		public readonly bool $replaced = false,
	) {
		parent::__construct($message);
	}
}
