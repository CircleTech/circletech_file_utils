<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/settings_test.php
// Checks how the app reads the stored age limit of the reports: a whole number of days from 0 to 36500 is the limit,
// anything else is not valid and counts as no limit; no stored value gives the default.

declare(strict_types=1);

namespace OCP {
	// what AppSettings needs of Nextcloud, where it is not loaded
	if (!interface_exists(IAppConfig::class)) {
		interface IAppConfig {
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

	finish();
}
