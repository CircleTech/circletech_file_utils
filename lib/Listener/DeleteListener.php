<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Listener;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Delete\DeleteInProgress;
use OCA\CircleTechFileUtils\Delete\DeleteRefused;
use OCA\CircleTechFileUtils\Delete\DeleteWithVersions;
use OCA\Files_Trashbin\Events\MoveToTrashEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Exceptions\AbortedEventException;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\InvalidPathException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * While the app deletes a file with its versions: looks at its copies once more just before Nextcloud deletes it, and
 * keeps that one file out of the trash. Every other deletion passes untouched.
 *
 * @template-implements IEventListener<BeforeNodeDeletedEvent|MoveToTrashEvent>
 */
class DeleteListener implements IEventListener {
	public function __construct(
		private DeleteInProgress $inProgress,
		private DeleteWithVersions $delete,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof MoveToTrashEvent) {
			if ($this->inProgress->deletes(self::id($event->getNode()))) {
				$event->disableTrashBin();
			}
			return;
		}
		$run = $event instanceof BeforeNodeDeletedEvent ? $this->inProgress->at($event->getNode()->getPath()) : null;
		if ($run === null) {
			return;
		}
		$run->seen = false;
		try {
			// Nextcloud deletes by path: after a rename, another file may be there by now, or a folder, or nothing
			if (self::id($event->getNode()) !== $run->fileId) {
				throw new DeleteRefused(DeleteRefused::CHANGED);
			}
			$this->delete->prepare($run);
			$run->seen = true;
		} catch (\Throwable $e) {
			$run->refused = DeleteRefused::from($e);
			$this->logger->warning('A deletion with versions was stopped: the file or its copies changed meanwhile', ['app' => Application::APP_ID, 'fileId' => $run->fileId, 'run' => $run->id, 'exception' => $e]);
			throw new AbortedEventException('the copies of the file are not ready to be overwritten');
		}
	}

	/** null when there is no file any more */
	private static function id(Node $node): ?int {
		try {
			return $node->getId();
		} catch (NotFoundException|InvalidPathException) {
			return null;
		}
	}
}
