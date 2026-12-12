<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Listener;

use OCA\CircleTechFileUtils\Compose\ComposeInProgress;
use OCA\Files_Versions\Events\CreateVersionEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Declines the version the versions app is about to store of a file being composed, when the administrator
 * switched versions for compose off. The versions app dispatches the event "to allow other apps to disable
 * versions for specific files".
 *
 * @template-implements IEventListener<CreateVersionEvent>
 */
class CreateVersionListener implements IEventListener {
	public function __construct(
		private ComposeInProgress $compose,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof CreateVersionEvent && $this->compose->declinesVersionOf($event->getNode()->getId())) {
			$event->disableVersions();
		}
	}
}
