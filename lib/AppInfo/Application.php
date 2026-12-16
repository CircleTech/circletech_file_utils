<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\AppInfo;

use OCA\CircleTechFileUtils\Capabilities;
use OCA\CircleTechFileUtils\ConfigLexicon;
use OCA\CircleTechFileUtils\Listener\BeforeUserDeletedListener;
use OCA\CircleTechFileUtils\Listener\CreateVersionListener;
use OCA\CircleTechFileUtils\Listener\DeleteListener;
use OCA\CircleTechFileUtils\Listener\FilesScriptListener;
use OCA\CircleTechFileUtils\Listener\FileSystemSetupListener;
use OCA\CircleTechFileUtils\Listener\SabrePluginListener;
use OCA\CircleTechFileUtils\Listener\TagChangeListener;
use OCA\CircleTechFileUtils\Listener\UserDeletedListener;
use OCA\CircleTechFileUtils\Notification\Notifier;
use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\Files_Sharing\Event\BeforeTemplateRenderedEvent;
use OCA\Files_Trashbin\Events\MoveToTrashEvent;
use OCA\Files_Versions\Events\CreateVersionEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\BeforeSabrePubliclyLoadedEvent;
use OCP\Files\Events\BeforeFileSystemSetupEvent;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\SystemTag\Events\TagDeletedEvent;
use OCP\SystemTag\TagAssignedEvent;
use OCP\SystemTag\TagUnassignedEvent;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'circletech_file_utils';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(BeforeFileSystemSetupEvent::class, FileSystemSetupListener::class);
		$context->registerEventListener(SabrePluginAddEvent::class, SabrePluginListener::class);
		// uploads through a public link: the public WebDAV server does not dispatch SabrePluginAddEvent
		$context->registerEventListener(BeforeSabrePubliclyLoadedEvent::class, SabrePluginListener::class);
		$context->registerEventListener(TagAssignedEvent::class, TagChangeListener::class);
		$context->registerEventListener(TagUnassignedEvent::class, TagChangeListener::class);
		$context->registerEventListener(TagDeletedEvent::class, TagChangeListener::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		// Delete with versions and previews; MoveToTrashEvent by class name only: the trash app may be disabled
		// before the other apps' listeners: it may stop the deletion, and they act as if the file were going
		$context->registerEventListener(BeforeNodeDeletedEvent::class, DeleteListener::class, 1000);
		$context->registerEventListener(MoveToTrashEvent::class, DeleteListener::class);
		$context->registerEventListener(BeforeUserDeletedEvent::class, BeforeUserDeletedListener::class);
		// after Nextcloud's own listener, which deletes the home folder
		$context->registerEventListener(UserDeletedEvent::class, BeforeUserDeletedListener::class, -100);
		// a class name only: the versions app may be disabled, and then the event is never dispatched
		$context->registerEventListener(CreateVersionEvent::class, CreateVersionListener::class);
		// the Sandbox marks: the user's Files, and a public link's page (class names only: files_sharing may be disabled)
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, FilesScriptListener::class);
		$context->registerEventListener(BeforeTemplateRenderedEvent::class, FilesScriptListener::class);
		$context->registerNotifierService(Notifier::class);
		$context->registerCapability(Capabilities::class);
		// the types of the age limit of the reports and of the Sandbox tag's id, for `occ config:app:set`
		$context->registerConfigLexicon(ConfigLexicon::class);
	}

	public function boot(IBootContext $context): void {
	}
}
