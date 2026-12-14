<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Listener;

use OCA\CircleTechFileUtils\Compose\ComposePlugin;
use OCA\CircleTechFileUtils\Filter\DavRequestState;
use OCA\CircleTechFileUtils\Filter\FilterPlugin;
use OCA\CircleTechFileUtils\Filter\FolderMarkPlugin;
use OCA\CircleTechFileUtils\Filter\Gate;
use OCA\CircleTechFileUtils\Sandbox\SandboxPlugin;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCA\DAV\Events\SabrePluginAddEvent;
use OCP\BeforeSabrePubliclyLoadedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Adds the app's WebDAV plugins: the folder filter to every WebDAV server, the user's and that of public links
 * (uploads to a shared folder through its link); compose only to the user's, where clients use it, and also when it
 * is switched off, so that its answer then says so (AppSettings::OFF_HEADER); the Sandbox property and the folder
 * rules' marks only to the user's, for the Files app (public link pages show no rule marks).
 *
 * @template-implements IEventListener<SabrePluginAddEvent|BeforeSabrePubliclyLoadedEvent>
 */
class SabrePluginListener implements IEventListener {
	public function __construct(
		private Gate $gate,
		private AppSettings $settings,
		private ComposePlugin $compose,
		private DavRequestState $davState,
		private SandboxPlugin $sandbox,
		private FolderMarkPlugin $marks,
	) {
	}

	public function handle(Event $event): void {
		$public = $event instanceof BeforeSabrePubliclyLoadedEvent;
		if (!$public && !$event instanceof SabrePluginAddEvent) {
			return;
		}
		$filter = $this->settings->isEnabled(AppSettings::FEATURE_FILTER);
		if ($filter) {
			$event->getServer()->addPlugin(new FilterPlugin($this->gate, $this->davState));
		}
		if (!$public) {
			$event->getServer()->addPlugin($this->compose);
			// a public link's page learns it from the page itself (FilesScriptListener), file drops included
			$event->getServer()->addPlugin($this->sandbox);
			if ($filter) {
				$event->getServer()->addPlugin($this->marks);
			}
		}
	}
}
