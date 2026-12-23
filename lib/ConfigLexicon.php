<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils;

use OCA\CircleTechFileUtils\Sandbox\SandboxTag;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\Config\Lexicon\Entry;
use OCP\Config\Lexicon\ILexicon;
use OCP\Config\Lexicon\Strictness;
use OCP\Config\ValueType;

/**
 * The app config keys whose type Nextcloud should know, so that `occ config:app:set` checks a value given without
 * `--type`. Keys not listed here keep working as before.
 */
class ConfigLexicon implements ILexicon {
	public function getStrictness(): Strictness {
		return Strictness::IGNORE;
	}

	public function getAppConfigs(): array {
		$switch = ' Any other value is not valid: the settings page shows it, and the daily job logs a warning.';
		return [
			new Entry(AppSettings::switchKey(AppSettings::FEATURE_FILTER), ValueType::BOOL, true,
				'Whether the folder rules are in effect.', note: 'true or false.' . $switch . ' The rules then stay in effect.'),
			new Entry(AppSettings::switchKey(AppSettings::FEATURE_TAILS), ValueType::BOOL, true,
				'Whether clients may read the folder tails.', note: 'true or false.' . $switch . ' The feature is then off.'),
			new Entry(AppSettings::switchKey(AppSettings::FEATURE_HASH), ValueType::BOOL, true,
				'Whether clients may ask for range hashes.', note: 'true or false.' . $switch . ' The feature is then off.'),
			new Entry(AppSettings::switchKey(AppSettings::FEATURE_COMPOSE), ValueType::BOOL, true,
				'Whether clients may compose files.', note: 'true or false.' . $switch . ' The feature is then off.'),
			new Entry(AppSettings::switchKey(AppSettings::FEATURE_DELETE), ValueType::BOOL, true,
				'Whether members of the allowed groups may delete files with their versions and previews.', note: 'true or false.' . $switch . ' The feature is then off.'),
			new Entry(AppSettings::switchKey(AppSettings::FEATURE_INVENTORY), ValueType::BOOL, true,
				'Whether a management server may read the inventory with an administrator\'s account.', note: 'true or false.' . $switch . ' The feature is then off.'),
			new Entry(AppSettings::DELETE_GROUPS, ValueType::ARRAY, [],
				'The ids of the groups whose members may delete files with their versions and previews.',
				note: 'A JSON list of distinct group ids, such as ["admin"]. Any other value lets nobody do it.'),
			new Entry(AppSettings::NOTIFY, ValueType::BOOL, true,
				'Whether administrators are notified of files that break a folder rule.', note: 'true or false.' . $switch . ' They are then notified.'),
			new Entry(AppSettings::COMPOSE_VERSIONS, ValueType::BOOL, true,
				'Whether a compose keeps the previous content of a file as a version.', note: 'true or false.' . $switch . ' It then keeps it.'),
			new Entry(AppSettings::REPORT_DAYS, ValueType::INT, AppSettings::REPORT_DAYS_DEFAULT,
				'Days a report of a folder rule is kept before a daily background job deletes it; 0 keeps every report until an administrator deletes it.',
				note: 'A whole number of days from 0 to ' . AppSettings::REPORT_DAYS_MAX . '; any other value deletes no report by age.'
					. ' A lower limit deletes the older reports at the next daily run, without a question.'),
			new Entry(SandboxTag::KEY, ValueType::INT, null,
				'The id of the system tag that Kraken puts on the root of each Team folder it keeps for training (a Sandbox), whose contents can be deleted for good at any time. Kraken writes it.',
				note: 'A whole number from 1 to ' . SandboxTag::ID_MAX . '; any other value, or the id of no tag, marks no folder. No folder rule may use the tag.'),
		];
	}

	public function getUserConfigs(): array {
		return [];
	}
}
