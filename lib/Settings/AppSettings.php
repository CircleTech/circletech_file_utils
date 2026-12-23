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
	public const FEATURE_DELETE = 'delete_with_versions';
	public const FEATURE_INVENTORY = 'inventory';
	public const FEATURES = [self::FEATURE_FILTER, self::FEATURE_TAILS, self::FEATURE_HASH, self::FEATURE_COMPOSE, self::FEATURE_DELETE,
		self::FEATURE_INVENTORY];
	/**
	 * The header, with OFF_VALUE, on the answer of a feature that is switched off, so a client can tell that answer
	 * from a refusal with the same status.
	 */
	public const OFF_HEADER = 'X-CFU-Feature';
	public const OFF_VALUE = 'off';

	public const NOTIFY = 'notify_admins';
	public const COMPOSE_VERSIONS = 'compose_store_version';
	/** The ids of the groups whose members may use FEATURE_DELETE; a JSON list, empty until an administrator fills it. */
	public const DELETE_GROUPS = 'delete_with_versions_groups';
	/** The stored texts of a switch, in any case: Nextcloud's own for true (NC:lib/private/AppConfig.php, getValueBool), and their opposites. */
	private const SWITCH_TEXTS = ['1', 'true', 'yes', 'on', '0', 'false', 'no', 'off'];
	/** The age limit of the reports, in days: the daily job deletes older ones; 0 keeps them until deleted by hand. */
	public const REPORT_DAYS = 'report_retention_days';
	public const REPORT_DAYS_DEFAULT = 90;
	/** The highest age limit (100 years): the settings API takes no more; a higher one stored is not valid. */
	public const REPORT_DAYS_MAX = 36500;

	/** @var array<string, true> the keys found stored with another type: Nextcloud logs each read of one, so once is enough */
	private array $conflicts = [];

	public function __construct(
		private IAppConfig $config,
	) {
	}

	/** The app config key of a feature's switch. */
	public static function switchKey(string $feature): string {
		return 'enabled_' . $feature;
	}

	/**
	 * Whether a feature is on. A switch whose stored value is not valid counts as off, except that of the folder rules:
	 * off would let in every file they refuse.
	 */
	public function isEnabled(string $feature): bool {
		return $this->readSwitch(self::switchKey($feature), $feature === self::FEATURE_FILTER);
	}

	public function setEnabled(string $feature, bool $enabled): void {
		$this->writeSwitch(self::switchKey($feature), $enabled);
	}

	public function notifyAdmins(): bool {
		return $this->readSwitch(self::NOTIFY, true);
	}

	public function setNotifyAdmins(bool $notify): void {
		$this->writeSwitch(self::NOTIFY, $notify);
	}

	public function composeStoresVersion(): bool {
		return $this->readSwitch(self::COMPOSE_VERSIONS, true);
	}

	public function setComposeStoresVersion(bool $store): void {
		$this->writeSwitch(self::COMPOSE_VERSIONS, $store);
	}

	/**
	 * A switch, true when nothing is stored. Its stored value is not valid when its text is neither true nor false, or
	 * when it has another type than boolean (or none), for which Nextcloud throws: it then counts as $whenInvalid. Such
	 * a value comes from around the page: occ with the app disabled, another app, a write to the database.
	 */
	private function readSwitch(string $key, bool $whenInvalid): bool {
		$text = $this->text($key);
		if ($text === null) {
			return true;
		}
		if (isset($this->conflicts[$key]) || !in_array(strtolower($text), self::SWITCH_TEXTS, true)) {
			return $whenInvalid;
		}
		try {
			return $this->config->getValueBool(Application::APP_ID, $key, true);
		} catch (AppConfigTypeConflictException) {
			$this->conflicts[$key] = true;
			return $whenInvalid;
		}
	}

	/**
	 * A setting's stored text, whatever its type; null when nothing is stored where the app stores it. Read among the
	 * values Nextcloud has loaded anyway: the switches are asked for in every request, and getDetails() would load the
	 * "lazy" values of all apps. A value stored as lazy is thus never seen here, in any request, and one stored as
	 * sensitive is seen encrypted: invalid() finds both.
	 */
	private function text(string $key): ?string {
		$text = $this->config->searchValues($key, false, IAppConfig::VALUE_STRING)[Application::APP_ID] ?? null;
		return $text === null ? null : (string)$text;
	}

	/** A setting's text wherever it is stored, when the app cannot read it as it is; null otherwise. */
	private function invalidText(string $key, \Closure $valid): ?string {
		$stored = $this->storedText($key);
		if ($stored === null) {
			return null;
		}
		$text = $this->text($key);
		return $text === null || !$valid($text) || isset($this->conflicts[$key]) ? $stored : null;
	}

	/** A switch's stored text when it is not valid; null otherwise. */
	private function invalidSwitch(string $key): ?string {
		$this->readSwitch($key, false); // finds another type
		return $this->invalidText($key, static fn (string $text): bool => in_array(strtolower($text), self::SWITCH_TEXTS, true));
	}

	private function writeSwitch(string $key, bool $on): void {
		$this->replace($key, fn () => $this->config->setValueBool(Application::APP_ID, $key, $on));
	}

	/** Writes a value. One stored with another type, which Nextcloud refuses to change, or as sensitive is replaced. */
	private function replace(string $key, \Closure $write): void {
		try {
			if ($this->config->isSensitive(Application::APP_ID, $key, null)) {
				// Nextcloud would keep it sensitive
				$this->config->deleteKey(Application::APP_ID, $key);
			}
		} catch (AppConfigUnknownKeyException) {
			// nothing stored
		}
		try {
			$write();
		} catch (AppConfigTypeConflictException) {
			// NC:lib/private/AppConfig.php, setTypedValue
			$this->config->deleteKey(Application::APP_ID, $key);
			$write();
		}
		unset($this->conflicts[$key]);
	}

	/**
	 * The ids of the groups whose members may delete with versions; none when the stored value is not a JSON list of
	 * distinct group ids, so that nobody may then.
	 *
	 * @return list<string>
	 */
	public function deleteGroups(): array {
		$text = $this->text(self::DELETE_GROUPS);
		$groups = $text === null ? null : self::groupIds(json_decode($text));
		if ($groups === null || isset($this->conflicts[self::DELETE_GROUPS])) {
			return [];
		}
		try {
			$this->config->getValueArray(Application::APP_ID, self::DELETE_GROUPS);
			return $groups;
		} catch (AppConfigTypeConflictException) {
			$this->conflicts[self::DELETE_GROUPS] = true;
			return [];
		}
	}

	/** The stored text of those groups when it is not valid; null otherwise. */
	public function deleteGroupsInvalid(): ?string {
		$this->deleteGroups(); // finds another type
		return $this->invalidText(self::DELETE_GROUPS, static fn (string $text): bool => self::groupIds(json_decode($text)) !== null);
	}

	/** @param list<string> $groups ids that groupIds() takes */
	public function setDeleteGroups(array $groups): void {
		$this->replace(self::DELETE_GROUPS, fn () => $this->config->setValueArray(Application::APP_ID, self::DELETE_GROUPS, $groups));
	}

	/**
	 * A list of distinct group ids, or null for anything else. A group that does not exist (any more) is none of its
	 * business: a user backend may not answer at the moment. From JSON, decode with objects as objects: {"0": "admin"}
	 * is no list.
	 *
	 * @return list<string>|null
	 */
	public static function groupIds(mixed $value): ?array {
		if (!is_array($value) || !array_is_list($value)) {
			return null;
		}
		foreach ($value as $id) {
			if (!is_string($id) || trim($id) === '') {
				return null;
			}
		}
		return count(array_unique($value, SORT_STRING)) === count($value) ? $value : null;
	}

	/**
	 * The settings whose stored value is not valid, by the names toArray() gives them, except the age limit of the
	 * reports (reportDaysInvalid()): what is stored, its key, and what counts instead (null: nobody may use the tool).
	 * A switch stored as lazy is never seen, so it counts as one that is not stored: on. For the page and the daily job
	 * only: this loads the lazy values of all apps.
	 *
	 * @return array<string, array{key: string, stored: string, counts: bool|null}>
	 */
	public function invalid(): array {
		$out = [];
		foreach (self::FEATURES as $f) {
			$stored = $this->invalidSwitch(self::switchKey($f));
			if ($stored !== null) {
				$out[$f] = ['key' => self::switchKey($f), 'stored' => $stored, 'counts' => $this->isEnabled($f)];
			}
		}
		foreach (['notifyAdmins' => self::NOTIFY, 'composeStoresVersion' => self::COMPOSE_VERSIONS] as $name => $key) {
			$stored = $this->invalidSwitch($key);
			if ($stored !== null) {
				$out[$name] = ['key' => $key, 'stored' => $stored, 'counts' => $name === 'notifyAdmins' ? $this->notifyAdmins() : $this->composeStoresVersion()];
			}
		}
		$stored = $this->deleteGroupsInvalid();
		if ($stored !== null) {
			$out['deleteWithVersionsGroups'] = ['key' => self::DELETE_GROUPS, 'stored' => $stored, 'counts' => null];
		}
		return $out;
	}

	/**
	 * The age limit of the reports in days; 0: no limit. Read as stored, not through getValueInt(), which casts a
	 * value stored while the app's lexicon was not loaded (the app disabled): "1,000" would become 1 day
	 * (NC:lib/private/AppConfig.php:418). A valid limit is a whole number of days from 0 to REPORT_DAYS_MAX, as the
	 * page and the API take it; the command line can store any other value (the lexicon checks only the type), and
	 * such a value counts as 0, so that a mistyped limit deletes nothing, which the daily job tells in the log.
	 */
	public function reportDays(): int {
		$stored = $this->storedText(self::REPORT_DAYS);
		if ($stored === null) {
			return self::REPORT_DAYS_DEFAULT;
		}
		return self::validDays($stored) ?? 0;
	}

	/** The age limit as stored when it is not a valid limit, which the daily job tells in the log; null otherwise. */
	public function reportDaysInvalid(): ?string {
		$stored = $this->storedText(self::REPORT_DAYS);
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

	/** A setting's text as stored, whatever its type and wherever it is stored; null when it is not set. */
	private function storedText(string $key): ?string {
		try {
			return (string)$this->config->getDetails(Application::APP_ID, $key)['value'];
		} catch (AppConfigUnknownKeyException) {
			return null;
		}
	}

	/** Forgets the app config read so far: a background-job worker runs for long in one process. */
	public function reload(): void {
		$this->config->clearCache();
		$this->conflicts = [];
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
		$this->replace(self::REPORT_DAYS, fn () => $this->config->setValueInt(Application::APP_ID, self::REPORT_DAYS, $days));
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
			'reportRetentionDays' => $this->reportDays(), 'reportRetentionInvalid' => $this->reportDaysInvalid() !== null,
			'deleteWithVersionsGroups' => $this->deleteGroups(), 'invalid' => array_keys($this->invalid())];
	}
}
