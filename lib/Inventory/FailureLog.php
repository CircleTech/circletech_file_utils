<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

use OCA\CircleTechFileUtils\AppInfo\Application;
use Psr\Log\LoggerInterface;

/** Says in the log where the inventory failed. */
class FailureLog {
	public function __construct(
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Not the exception itself: its message and trace can hold SQL with values, paths and personal data.
	 *
	 * @param string $why the app's own words, without any value from the data
	 */
	public function note(string $what, \Throwable $e, string $why = ''): void {
		$this->logger->error('The inventory could not read {what}: {class} at {file}:{line} {why}', [
			'app' => Application::APP_ID,
			'what' => $what,
			'class' => $e::class,
			'file' => basename($e->getFile()),
			'line' => $e->getLine(),
			'why' => $why,
		]);
	}
}
