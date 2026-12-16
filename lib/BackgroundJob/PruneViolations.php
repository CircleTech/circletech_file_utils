<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\BackgroundJob;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Db\ViolationMapper;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Once a day: deletes the reports older than the age limit (none when there is no limit), and names in the log every
 * setting of the app whose stored value is not valid.
 */
class PruneViolations extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ViolationMapper $violations,
		private AppSettings $settings,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
	}

	protected function run($argument): void {
		// a background-job worker keeps the app config it read first; the limit may have changed since
		$this->settings->reload();
		foreach ($this->settings->invalid() as $setting) {
			$this->logger->warning('The setting {key} is stored as "{value}", which is not valid: {effect} until it is {valid}, neither lazy nor sensitive', [
				'app' => Application::APP_ID,
				'key' => $setting['key'],
				'value' => $setting['stored'],
				'valid' => $setting['counts'] === null ? 'a JSON list of distinct group ids, stored with the type array' : 'true or false, stored with the type boolean',
				'effect' => match ($setting['counts']) {
					null => 'nobody may delete with versions',
					true => 'it counts as on',
					false => 'it counts as off',
				},
			]);
		}
		$invalid = $this->settings->reportDaysInvalid();
		if ($invalid !== null) {
			$this->logger->warning('The age limit of the reports of folder rules, report_retention_days, is "{value}", which is not a whole number of days from 0 to {max}: no report is deleted by age until it is one', [
				'app' => Application::APP_ID,
				'value' => $invalid,
				'max' => AppSettings::REPORT_DAYS_MAX,
			]);
		}
		$since = $this->settings->reportsKeptSince($this->time->getTime());
		if ($since === 0) {
			return;
		}
		$deleted = $this->violations->deleteOlderThan($since);
		if ($deleted > 0) {
			$this->logger->warning('The daily job deleted reports of folder rules older than the age limit of {days} days: {count}', [
				'app' => Application::APP_ID,
				'days' => $this->settings->reportDays(),
				'count' => $deleted,
			]);
		}
	}
}
