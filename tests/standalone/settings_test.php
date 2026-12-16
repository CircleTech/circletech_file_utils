<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/settings_test.php
// Checks how the app reads its stored settings. The age limit of the reports: a whole number of days from 0 to 36500 is
// the limit, anything else is not valid and counts as no limit; no stored value gives the default. The switches: true
// and false, as Nextcloud writes them; anything else, and any other stored type, is not valid and counts as the safer
// side. The groups that may delete with versions: a JSON list of distinct group ids; anything else allows nobody.

declare(strict_types=1);

namespace OCP {
	// what AppSettings needs of Nextcloud, where it is not loaded
	if (!interface_exists(IAppConfig::class)) {
		interface IAppConfig {
			public const VALUE_STRING = 4;
		}
	}
}

namespace OCP\AppFramework {
	// the base of the app's Application class, whose APP_ID AppSettings reads
	if (!class_exists(App::class)) {
		abstract class App {
		}
	}
}

namespace OCP\AppFramework\Bootstrap {
	if (!interface_exists(IBootstrap::class)) {
		interface IBootstrap {
		}
	}
}

namespace OCP\Exceptions {
	if (!class_exists(AppConfigUnknownKeyException::class)) {
		class AppConfigUnknownKeyException extends \Exception {
		}
	}
	if (!class_exists(AppConfigTypeConflictException::class)) {
		class AppConfigTypeConflictException extends \Exception {
		}
	}
}

namespace {
	require __DIR__ . '/autoload.php';
	require __DIR__ . '/report.php';

	use OCA\CircleTechFileUtils\Settings\AppSettings;
	use OCP\Exceptions\AppConfigTypeConflictException;
	use OCP\Exceptions\AppConfigUnknownKeyException;

	/** An app config holding one stored text for the age limit, or none (null). */
	final class OneValueConfig implements \OCP\IAppConfig {
		public function __construct(
			private ?string $stored,
		) {
		}

		/** @return array<string, mixed> */
		public function getDetails(string $app, string $key): array {
			if ($this->stored === null) {
				throw new AppConfigUnknownKeyException('unknown config key');
			}
			return ['app' => $app, 'key' => $key, 'value' => $this->stored];
		}
	}

	/** The limit read from a stored text, and whether it is not valid. */
	function limitOf(?string $stored): array {
		$settings = new AppSettings(new OneValueConfig($stored));
		return [$settings->reportDays(), $settings->reportDaysInvalid() !== null];
	}

	check(limitOf(null) === [AppSettings::REPORT_DAYS_DEFAULT, false], 'no stored limit: the default, valid', json_encode(limitOf(null)));

	// stored text => days
	$valid = ['0' => 0, '00' => 0, '7' => 7, '007' => 7, '90' => 90, '36500' => 36500, '036500' => 36500];
	foreach ($valid as $stored => $days) {
		$stored = (string)$stored;
		tally(limitOf($stored) === [$days, false], 'a whole number of days from 0 to 36500, leading zeros too: that limit, valid', json_encode($stored) . ' -> ' . json_encode(limitOf($stored)));
	}

	$invalid = ['36501', '99999', '100000', '9223372036854775807', str_repeat('9', 40), '-5', '-0', '+5', ' 45', '45 ', "45\n", "45\r\n",
		"4\t5", '', '1,000', '1.5', '45.0', '1e3', '0x10', 'true', '[]', '٤٥', '４５'];
	foreach ($invalid as $stored) {
		tally(limitOf($stored) === [0, true], 'anything else (a sign, a space, a line break, digits of another script, above 36500): no limit, not valid', json_encode($stored) . ' -> ' . json_encode(limitOf($stored)));
	}

	/**
	 * An app config that keeps types as Nextcloud's does: a value of another type than the one asked for throws, one
	 * stored without a type ("mixed") is read as the type asked for. A value may be stored as lazy, which only
	 * getDetails() finds, or as sensitive, which searchValues() gives encrypted.
	 */
	final class TypedConfig implements \OCP\IAppConfig {
		/** @var list<string> the keys read with a conflict, which Nextcloud logs each time */
		public array $conflicts = [];
		/** how often the lazy values of all apps were loaded */
		public int $lazyLoads = 0;

		/** @param array<string, array{0: string, 1: string, 2?: string}> $stored key => [type, text, "lazy" or "sensitive"] */
		public function __construct(
			public array $stored = [],
		) {
		}

		private function text(string $key, string $type, string $default): string {
			if (!isset($this->stored[$key]) || ($this->stored[$key][2] ?? '') === 'lazy') {
				return $default;
			}
			[$has, $text] = $this->stored[$key];
			if ($has !== 'mixed' && $has !== $type) {
				$this->conflicts[] = $key;
				throw new AppConfigTypeConflictException($key);
			}
			return $text;
		}

		private function write(string $key, string $type, string $text): bool {
			$this->text($key, $type, '');
			$flag = $this->stored[$key][2] ?? '';
			$this->stored[$key] = $flag === 'sensitive' ? [$type, $text, $flag] : [$type, $text];
			return true;
		}

		public function getValueBool(string $app, string $key, bool $default = false): bool {
			return in_array(strtolower($this->text($key, 'boolean', $default ? 'true' : 'false')), ['1', 'true', 'yes', 'on'], true);
		}

		public function getValueArray(string $app, string $key, array $default = []): array {
			$value = json_decode($this->text($key, 'array', json_encode($default)), true);
			return is_array($value) ? $value : [];
		}

		public function setValueBool(string $app, string $key, bool $value): bool {
			return $this->write($key, 'boolean', $value ? '1' : '0');
		}

		public function setValueArray(string $app, string $key, array $value): bool {
			return $this->write($key, 'array', json_encode($value));
		}

		/** @return array<string, string> */
		public function searchValues(string $key, bool $lazy = false, ?int $typedAs = null): array {
			$flag = $this->stored[$key][2] ?? '';
			return !isset($this->stored[$key]) || $flag === 'lazy' ? [] : ['circletech_file_utils' => $flag === 'sensitive' ? 'encrypted' : $this->stored[$key][1], 'another_app' => 'no'];
		}

		public function isSensitive(string $app, string $key, ?bool $lazy = false): bool {
			if (!isset($this->stored[$key])) {
				throw new AppConfigUnknownKeyException('unknown config key');
			}
			return ($this->stored[$key][2] ?? '') === 'sensitive';
		}

		public function deleteKey(string $app, string $key): void {
			unset($this->stored[$key]);
		}

		public function clearCache(): void {
		}

		/** @return array<string, mixed> */
		public function getDetails(string $app, string $key): array {
			$this->lazyLoads++;
			if (!isset($this->stored[$key])) {
				throw new AppConfigUnknownKeyException('unknown config key');
			}
			return ['app' => $app, 'key' => $key, 'value' => $this->stored[$key][1]];
		}
	}

	// each switch: its key, how it is read, what an invalid value counts as, its name among the invalid ones
	$switches = [['notify_admins', static fn (AppSettings $s): bool => $s->notifyAdmins(), true, 'notifyAdmins'],
		['compose_store_version', static fn (AppSettings $s): bool => $s->composeStoresVersion(), true, 'composeStoresVersion']];
	foreach (AppSettings::FEATURES as $f) {
		$switches[] = ['enabled_' . $f, static fn (AppSettings $s): bool => $s->isEnabled($f), $f === AppSettings::FEATURE_FILTER, $f];
	}
	foreach ($switches as [$key, $read, $whenInvalid, $name]) {
		/** what the switch counts as, and whether it is named as not valid */
		$state = static function (?array $stored) use ($key, $read, $name): array {
			$settings = new AppSettings(new TypedConfig($stored === null ? [] : [$key => $stored]));
			return [$read($settings), array_keys($settings->invalid()) === [$name]];
		};
		tally($state(null) === [true, false], 'a switch that is not stored: on, valid', $key . ' ' . json_encode($state(null)));
		foreach (['1', 'true', 'YES', 'on'] as $text) {
			tally($state(['mixed', $text]) === [true, false], 'a switch stored as true: on, valid', $key . ' ' . $text);
		}
		foreach (['0', 'false', 'No', 'OFF'] as $text) {
			tally($state(['mixed', $text]) === [false, false], 'a switch stored as false: off, valid', $key . ' ' . $text);
		}
		tally($state(['boolean', '1']) === [true, false] && $state(['boolean', '0']) === [false, false], 'a switch stored as a boolean: as stored, valid', $key);
		foreach ([['mixed', 'maybe'], ['mixed', ''], ['mixed', ' true'], ['mixed', '2'], ['string', 'yes'], ['string', 'no'], ['integer', '1'], ['integer', '0'], ['array', '[]']] as $stored) {
			tally($state($stored) === [$whenInvalid, true], 'any other text or type: not valid, the folder rules, the notices and the compose versions on, the rest off',
				$key . ' ' . json_encode($stored) . ' -> ' . json_encode($state($stored)));
		}
		tally($state(['boolean', '0', 'lazy']) === [true, true], 'a switch stored as lazy is never seen: on, as one not stored, and not valid', $key . ' ' . json_encode($state(['boolean', '0', 'lazy'])));
		tally($state(['boolean', '1', 'sensitive']) === [$whenInvalid, true], 'a switch stored as sensitive: not valid', $key . ' ' . json_encode($state(['boolean', '1', 'sensitive'])));
		$config = new TypedConfig([$key => ['boolean', '0']]);
		$settings = new AppSettings($config);
		$read($settings);
		tally($config->lazyLoads === 0, 'a switch that is off is read without the lazy values of all apps', $key . ' ' . $config->lazyLoads);
		foreach ([['string', 'yes'], ['mixed', 'maybe'], ['boolean', '1', 'lazy'], ['boolean', '1', 'sensitive']] as $stored) {
			$config = new TypedConfig([$key => $stored]);
			$settings = new AppSettings($config);
			$read($settings);
			match ($name) {
				'notifyAdmins' => $settings->setNotifyAdmins(false),
				'composeStoresVersion' => $settings->setComposeStoresVersion(false),
				default => $settings->setEnabled($name, false),
			};
			tally($config->stored[$key] === ['boolean', '0'] && $read($settings) === false && $settings->invalid() === [], 'a new value replaces one that was not valid', $key . ' ' . json_encode($stored) . ' -> ' . json_encode($config->stored[$key]));
		}
	}

	$config = new TypedConfig(['enabled_tails' => ['string', 'yes']]);
	$settings = new AppSettings($config);
	for ($i = 0; $i < 5; $i++) {
		$settings->isEnabled(AppSettings::FEATURE_TAILS);
	}
	check($config->conflicts === ['enabled_tails'], 'a switch of another type is asked for once: Nextcloud logs each time', json_encode($config->conflicts));

	$groups = static function (?array $stored): array {
		$settings = new AppSettings(new TypedConfig($stored === null ? [] : [AppSettings::DELETE_GROUPS => $stored]));
		return [$settings->deleteGroups(), $settings->deleteGroupsInvalid() !== null];
	};
	check($groups(null) === [[], false], 'no stored groups: nobody, valid', json_encode($groups(null)));
	foreach (['[]' => [], '["admin"]' => ['admin'], '["1","01","a b"]' => ['1', '01', 'a b']] as $text => $list) {
		tally($groups(['array', $text]) === [$list, false] && $groups(['mixed', $text]) === [$list, false], 'a JSON list of distinct group ids: those groups, valid', $text . ' -> ' . json_encode($groups(['array', $text])));
	}
	foreach ([['mixed', 'admin'], ['mixed', ''], ['mixed', 'null'], ['mixed', '"admin"'], ['mixed', '{"a":"admin"}'], ['array', '["admin","admin"]'], ['array', '["admin",""]'],
		['array', '["admin",1]'], ['array', '[["admin"]]'], ['array', '{"0":"admin"}'], ['mixed', '["admin"'], ['string', '["admin"]'], ['boolean', '1'], ['array', '["admin"]', 'lazy'], ['array', '["admin"]', 'sensitive']] as $stored) {
		tally($groups($stored) === [[], true], 'anything else allows nobody, not valid', json_encode($stored) . ' -> ' . json_encode($groups($stored)));
	}

	finish();
}
