<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Listener;

use OCA\CircleTechFileUtils\Filter\DavRequestState;
use OCA\CircleTechFileUtils\Filter\FilterWrapper;
use OCA\CircleTechFileUtils\Filter\Gate;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\BeforeFileSystemSetupEvent;
use OCP\Files\IHomeStorage;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;

/**
 * Puts the folder filter's storage wrapper around every mount except the root (previews, app data) and shares
 * (a share's writes reach its owner's storage, which is wrapped).
 *
 * Priority 1 makes it the outermost wrapper, as the antivirus app's: inside server-side encryption it would read
 * encrypted bytes.
 *
 * @template-implements IEventListener<BeforeFileSystemSetupEvent>
 */
class FileSystemSetupListener implements IEventListener {
	public function __construct(
		private Gate $gate,
		private AppSettings $settings,
		private DavRequestState $davState,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeFileSystemSetupEvent || !$this->settings->isEnabled(AppSettings::FEATURE_FILTER)) {
			return;
		}
		$gate = $this->gate;
		$davState = $this->davState;
		$event->addStorageWrapper(FilterWrapper::class, static function (string $mountPoint, IStorage $storage) use ($gate, $davState): IStorage {
			if ($mountPoint === '/'
				|| $storage->instanceOfStorage(ISharedStorage::class)
				|| $storage->instanceOfStorage(FilterWrapper::class)) {
				return $storage;
			}
			return new FilterWrapper([
				'storage' => $storage,
				'gate' => $gate,
				'mountPoint' => $mountPoint,
				'isHome' => $storage->instanceOfStorage(IHomeStorage::class),
				'davState' => $davState,
			]);
		}, 1);
	}
}
