<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\BackgroundJob;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Db\ViolationMapper;
use OCA\CircleTechFileUtils\Notification\Notifier;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IGroupManager;
use OCP\Notification\IManager;

/**
 * Once an hour: one notification per rule and folder for the violations recorded since the last run, to every
 * administrator. Switched off, it still marks the rows, so that switching it on does not flood the bell.
 */
class NotifyAdmins extends TimedJob {
	private const BATCH = 5000;

	public function __construct(
		ITimeFactory $time,
		private ViolationMapper $violations,
		private AppSettings $settings,
		private IManager $notifications,
		private IGroupManager $groups,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		$rows = $this->violations->findUnnotified(self::BATCH);
		if ($rows === []) {
			return;
		}
		if ($this->settings->notifyAdmins()) {
			// one notification per rule and run: a folder tree full of violations must not flood the bell
			$groups = [];
			foreach ($rows as $v) {
				$path = (string)$v->getPath();
				$slash = strrpos($path, '/');
				$key = (int)$v->getRuleId();
				$groups[$key] ??= ['rule' => (string)$v->getRuleName(), 'folders' => [], 'refused' => 0, 'reported' => 0];
				$groups[$key]['folders'][$slash === false ? '' : substr($path, 0, $slash)] = true;
				$groups[$key][(int)$v->getRefused() === 1 ? 'refused' : 'reported']++;
			}
			$admins = $this->groups->get('admin')?->getUsers() ?? [];
			foreach ($groups as $ruleId => $g) {
				$folders = array_keys($g['folders']);
				$parameters = [
					'rule' => $g['rule'],
					'folder' => count($folders) === 1 ? (string)$folders[0] : '',
					'folders' => count($folders),
					'refused' => $g['refused'],
					'reported' => $g['reported'],
				];
				foreach ($admins as $admin) {
					$n = $this->notifications->createNotification();
					$n->setApp(Application::APP_ID)
						->setUser($admin->getUID())
						->setDateTime($this->time->getDateTime())
						->setObject('rule', substr(md5($ruleId . '|' . $this->time->getTime()), 0, 16))
						->setSubject(Notifier::SUBJECT_VIOLATIONS, $parameters);
					$this->notifications->notify($n);
				}
			}
		}
		$this->violations->markNotified(array_map(static fn ($v): int => $v->getId(), $rows));
	}
}
