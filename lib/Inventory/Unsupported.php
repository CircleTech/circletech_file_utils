<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

/** This server cannot give a part, for example because a class of another app is not as this app knows it. */
class Unsupported extends \Exception {
	public const UNSUPPORTED = 'unsupported';
	public const NO_TEAMS_APP = 'teams_app_missing';

	public function __construct(
		string $message,
		public readonly string $reason = self::UNSUPPORTED,
	) {
		parent::__construct($message);
	}
}
