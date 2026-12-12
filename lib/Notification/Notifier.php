<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Notification;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/** Turns the grouped violation notifications into text for the administrator's bell. */
class Notifier implements INotifier {
	public const SUBJECT_VIOLATIONS = 'violations';

	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('CircleTech File Utils');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || $notification->getSubject() !== self::SUBJECT_VIOLATIONS) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$p = $notification->getSubjectParameters();
		$rule = (string)($p['rule'] ?? '');
		$folder = (string)($p['folder'] ?? '');
		$folders = (int)($p['folders'] ?? 1);
		$refused = (int)($p['refused'] ?? 0);
		$reported = (int)($p['reported'] ?? 0);
		$notification->setParsedSubject($folder !== ''
			? $l->t('Folder rule "%1$s": files that break it were written to %2$s', [$rule, $folder])
			: $l->n('Folder rule "%1$s": files that break it were written to %n folder', 'Folder rule "%1$s": files that break it were written to %n folders', $folders, [$rule]));
		// whole sentences, so that no language has to fit its grammar to a list glued together here
		$sentences = [];
		if ($refused > 0) {
			$sentences[] = $l->n('%n file was refused.', '%n files were refused.', $refused);
		}
		if ($reported > 0) {
			$sentences[] = $l->n('%n file was let through and reported.', '%n files were let through and reported.', $reported);
		}
		// TRANSLATORS: the app's name stays in its basic form; the word for "app" carries the grammar
		$sentences[] = $l->t('The list is on the administration page of the app CircleTech File Utils.');
		$notification->setParsedMessage(implode(' ', $sentences));
		$notification->setLink($this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]));
		$notification->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath('core', 'actions/error.svg')));
		return $notification;
	}
}
