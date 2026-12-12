<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Files;

/** A file's bytes could not be read as its record describes them. The code says why. */
final class ReadException extends \RuntimeException {
	/** the stream could not be positioned at the wanted offset */
	public const SEEK = 1;
	/** the stream ended before the wanted bytes did */
	public const SHORT = 2;
	/** the stream goes on past the recorded size */
	public const LONG = 3;
	/** Nextcloud's record lists the file, but its storage does not have it */
	public const GONE = 4;

	public function __construct(int $code, string $message) {
		parent::__construct($message, $code);
	}
}
