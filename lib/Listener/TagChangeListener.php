<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Listener;

use OCA\CircleTechFileUtils\Filter\RuleRepository;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\SystemTag\Events\TagDeletedEvent;
use OCP\SystemTag\TagAssignedEvent;
use OCP\SystemTag\TagUnassignedEvent;

/**
 * A tag put on or taken off a file, or deleted: the cached list of ruled folders may be stale.
 *
 * @template-implements IEventListener<TagAssignedEvent|TagUnassignedEvent|TagDeletedEvent>
 */
class TagChangeListener implements IEventListener {
	public function __construct(
		private RuleRepository $rules,
	) {
	}

	public function handle(Event $event): void {
		if ((($event instanceof TagAssignedEvent || $event instanceof TagUnassignedEvent) && $event->getObjectType() === 'files')
			|| $event instanceof TagDeletedEvent) {
			$this->rules->invalidate();
		}
	}
}
