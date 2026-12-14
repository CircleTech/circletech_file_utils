<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Listener;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Filter\FolderMarks;
use OCA\CircleTechFileUtils\Filter\Gate;
use OCA\CircleTechFileUtils\Sandbox\SandboxTag;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\Files_Sharing\Event\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Share\IShare;
use OCP\Util;

/**
 * Loads the Sandbox marks and the folder rules' marks into the Files app, as Group folders loads its own (an init
 * script, so that the list's header and actions are registered before the list is set up):
 * - on the user's Files, while a Sandbox tag is honoured or a switched-on rule that refuses files is on a folder
 *   (FolderMarks::anyMark()); each file and folder then says where it is through the WebDAV properties of SandboxPlugin
 *   and FolderMarkPlugin;
 * - on the page of a public link to a folder in a Sandbox or to its root, with the initial state "sandbox": every
 *   folder the page lists is in the Sandbox, and the page has no row for the shared folder itself, which would carry
 *   the badge of a root; a file drop never asks WebDAV for its folder
 *   (NC:apps/files_sharing/lib/DefaultPublicShareTemplateProvider.php:94). Not on the link's password page, which
 *   dispatches the same event with a scope (NC:apps/files_sharing/lib/Controller/ShareController.php:95-119), and
 *   not for a link to a single file, which shows no Sandbox folder.
 *
 * Loads into the user's Files the script that tells an exempt administrator what a folder rule would have refused, when
 * a rule exempts the account. Not on a link's page: a write through a link has no account, so nothing is exempt there.
 *
 * @template-implements IEventListener<LoadAdditionalScriptsEvent|BeforeTemplateRenderedEvent>
 */
class FilesScriptListener implements IEventListener {
	public const SCRIPT = 'files';
	public const STATE = 'sandbox';
	public const EXEMPT_SCRIPT = 'exempt';

	public function __construct(
		private SandboxTag $sandbox,
		private IInitialState $initialState,
		private Gate $gate,
		private AppSettings $settings,
		private FolderMarks $marks,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof LoadAdditionalScriptsEvent) {
			if ($this->sandbox->honouredId() !== null || $this->anyRuleMark()) {
				$this->load();
			}
			try {
				if ($this->settings->isEnabled(AppSettings::FEATURE_FILTER) && $this->gate->exemptAnywhere()) {
					Util::addScript(Application::APP_ID, self::EXEMPT_SCRIPT);
				}
			} catch (\Throwable) {
				// rules that cannot be read cost a message, not the Files page
			}
			return;
		}
		if (!$event instanceof BeforeTemplateRenderedEvent || $event->getScope() !== null) {
			return;
		}
		$share = $event->getShare();
		if (!in_array($share->getShareType(), [IShare::TYPE_LINK, IShare::TYPE_EMAIL], true) || $this->sandbox->honouredId() === null) {
			return;
		}
		try {
			$node = $share->getNode();
		} catch (NotFoundException) {
			return;
		}
		if ($node instanceof Folder && $this->sandbox->placeOf($node) !== null) {
			$this->initialState->provideInitialState(self::STATE, true);
			$this->load();
		}
	}

	private function load(): void {
		Util::addInitScript(Application::APP_ID, self::SCRIPT);
		Util::addStyle(Application::APP_ID, self::SCRIPT);
	}

	private function anyRuleMark(): bool {
		try {
			return $this->marks->anyMark();
		} catch (\Throwable) {
			// rules that cannot be read cost the marks, not the Files page
			return false;
		}
	}
}
