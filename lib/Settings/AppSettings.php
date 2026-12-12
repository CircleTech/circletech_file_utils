<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Settings;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\Exceptions\AppConfigUnknownKeyException;
use OCP\IAppConfig;

/** The administrator's switches, in the app config. */
class AppSettings {
	public const FEATURE_FILTER = 'folder_filter';
	public const FEATURE_TAILS = 'tails';
	public const FEATURE_HASH = 'range_hash';
	public const FEATURE_COMPOSE = 'compose';
	public const FEATURES = [self::FEATURE_FILTER, self::FEATURE_TAILS, self::FEATURE_HASH, self::FEATURE_COMPOSE];
	/**
	 * The header, with OFF_VALUE, on the answer of a feature that is switched off, so a client can tell that answer
	 * from a refusal with the same status.
	 */
	public const OFF_HEADER = 'X-CFU-Feature';
	public const OFF_VALUE = 'off';

	private const NOTIFY = 'notify_admins';
	private const COMPOSE_VERSIONS = 'compose_store_version';
	/** The age limit of the reports, in days: the daily job deletes older ones; 0 keeps them until deleted by hand. */
	public const REPORT_DAYS = 'report_retention_days';
	public const REPORT_DAYS_DEFAULT = 90;
	/** The highest age limit (100 years): the settings API takes no more; a higher one stored is not valid. */
	public const REPORT_DAYS_MAX = 36500;

	public function __construct(
		private IAppConfig $config,
	) {
	}

	public function isEnabled(string $feature): bool {
		return $this->config->getValueBool(Application::APP_ID, 'enabled_' . $feature, true);
	}

	public function setEnabled(string $feature, bool $enabled): void {
		$this->config->setValueBool(Application::APP_ID, 'enabled_' . $feature, $enabled);
	}

	public function notifyAdmins(): bool {
		return $this->config->getValueBool(Application::APP_ID, self::NOTIFY, true);
	}

	public function setNotifyAdmins(bool $notify): void {
		$this->config->setValueBool(Application::APP_ID, self::NOTIFY, $notify);
	}

	public function composeStoresVersion(): bool {
		return $this->config->getValueBool(Application::APP_ID, self::COMPOSE_VERSIONS, true);
	}

	public function setComposeStoresVersion(bool $store): void {
		$this->config->setValueBool(Application::APP_ID, self::COMPOSE_VERSIONS, $store);
	}

	/**
	 * The age limit of the reports in days; 0: no limit. Read as stored, not through getValueInt(), which casts a
	 * value stored while the app's lexicon was not loaded (the app disabled): "1,000" would become 1 day
	 * (NC:lib/private/AppConfig.php:418). A valid limit is a whole number of days from 0 to REPORT_DAYS_MAX, as the
	 * page and the API take it; the command line can store any other value (the lexicon checks only the type), and
	 * such a value counts as 0, so that a mistyped limit deletes nothing, which the daily job tells in the log.
	 */
	public function reportDays(): int {
		$stored = $this->reportDaysStored();
		if ($stored === null) {
			return self::REPORT_DAYS_DEFAULT;
		}
		return self::validDays($stored) ?? 0;
	}

	/** The age limit as stored when it is not a valid limit, which the daily job tells in the log; null otherwise. */
	public function reportDaysInvalid(): ?string {
		$stored = $this->reportDaysStored();
		return $stored !== null && self::validDays($stored) === null ? $stored : null;
	}

	/** The days of a stored limit: digits only, at most REPORT_DAYS_MAX; null for anything else (a sign, a space). */
	private static function validDays(string $stored): ?int {
		// D: "$" at the very end, not before a final line break
		if (preg_match('/^[0-9]+$/D', $stored) !== 1) {
			return null;
		}
		$digits = ltrim($stored, '0');
		// no longer than the maximum before the cast, which would overflow on a long one
		return strlen($digits) <= strlen((string)self::REPORT_DAYS_MAX) && (int)$digits <= self::REPORT_DAYS_MAX ? (int)$digits : null;
	}

	/** The age limit's stored text; null when it is not set. */
	private function reportDaysStored(): ?string {
		try {
			return (string)$this->config->getDetails(Application::APP_ID, self::REPORT_DAYS)['value'];
		} catch (AppConfigUnknownKeyException) {
			return null;
		}
	}

	/** Forgets the app config read so far: a background-job worker runs for long in one process. */
	public function reload(): void {
		$this->config->clearCache();
	}

	/** The Unix time $days days before $now: $now for 0 days or fewer, 0 for more days than since 1970. */
	public static function daysBefore(int $now, int $days): int {
		if ($days <= 0) {
			return $now;
		}
		if ($days > intdiv($now, 24 * 3600)) {
			return 0;
		}
		return $now - $days * 24 * 3600;
	}

	public function setReportDays(int $days): void {
		try {
			$this->config->setValueInt(Application::APP_ID, self::REPORT_DAYS, $days);
		} catch (AppConfigTypeConflictException) {
			// stored with another type (occ's --type=string, for one), which setValueInt() refuses to change
			// (NC:lib/private/AppConfig.php:537-550): the limit chosen replaces it as an integer
			$this->config->deleteKey(Application::APP_ID, self::REPORT_DAYS);
			$this->config->setValueInt(Application::APP_ID, self::REPORT_DAYS, $days);
		}
	}

	/**
	 * The Unix time from which on reports are kept, for the age limit at $now: older ones wait for the daily job to
	 * delete them. 0 when there is no limit, or one longer than the time since 1970.
	 */
	public function reportsKeptSince(int $now): int {
		$days = $this->reportDays();
		return $days === 0 ? 0 : self::daysBefore($now, $days);
	}

	/** @return array<string, mixed> */
	public function toArray(): array {
		$features = [];
		foreach (self::FEATURES as $f) {
			$features[$f] = $this->isEnabled($f);
		}
		return ['features' => $features, 'notifyAdmins' => $this->notifyAdmins(), 'composeStoresVersion' => $this->composeStoresVersion(),
			'reportRetentionDays' => $this->reportDays(), 'reportRetentionInvalid' => $this->reportDaysInvalid() !== null];
	}
}
