<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/audit_status_test.php
// Checks when the settings page says that Nextcloud records the uses of "Delete with versions and previews": with the
// Auditing app on, and a log level or condition that lets its entries of level "info" through for every user.

declare(strict_types=1);

namespace OCP {
	if (!interface_exists(IConfig::class)) {
		interface IConfig {
		}
	}
	if (!interface_exists(ILogger::class)) {
		interface ILogger {
			public const DEBUG = 0;
			public const INFO = 1;
			public const WARN = 2;
		}
	}
}

namespace OCP\App {
	if (!interface_exists(IAppManager::class)) {
		interface IAppManager {
		}
	}
}

namespace {
	require __DIR__ . '/autoload.php';
	require __DIR__ . '/report.php';

	use OCA\CircleTechFileUtils\Delete\AuditStatus;

	final class FixedConfig implements \OCP\IConfig {
		public function __construct(
			private array $values,
		) {
		}

		public function getSystemValue(string $key, mixed $default = ''): mixed {
			return $this->values[$key] ?? $default;
		}
	}

	final class FixedApps implements \OCP\App\IAppManager {
		public function __construct(
			private array $on,
		) {
		}

		public function isEnabledForAnyone(string $appId): bool {
			return in_array($appId, $this->on, true);
		}
	}

	$status = static fn (array $config, bool $on = true): array => (new AuditStatus(new FixedApps($on ? ['admin_audit'] : ['files']), new FixedConfig($config)))->read();

	check($status([], false)['app'] === false && $status([])['app'] === true, 'whether the Auditing app is on');

	$cases = [
		['the default log level, warnings', [], false],
		['level info', ['loglevel' => 1], true],
		['level debug, as a text', ['loglevel' => '0'], true],
		['level errors', ['loglevel' => 3], false],
		['a level that is no number: Nextcloud takes warnings', ['loglevel' => 'debug'], false],
		['a condition for the app', ['log.condition' => ['apps' => ['admin_audit']]], true],
		['a condition for another app', ['log.condition' => ['apps' => ['files']]], false],
		['a condition for some users only', ['log.condition' => ['users' => ['bob']]], false],
		['a match for the app', ['log.condition' => ['matches' => [['apps' => ['admin_audit']]]]], true],
		['a match for the app at a level too high', ['loglevel' => 1, 'log.condition' => ['matches' => [['apps' => ['admin_audit'], 'loglevel' => 2]]]], false],
		['a match for the app and some users: not for all', ['log.condition' => ['matches' => [['apps' => ['admin_audit'], 'users' => ['bob'], 'loglevel' => 0]]]], false],
		['a match for every app at info', ['log.condition' => ['matches' => [['loglevel' => 1]]]], true],
		['a match for another app does not matter', ['loglevel' => 1, 'log.condition' => ['matches' => [['apps' => ['files'], 'loglevel' => 4]]]], true],
		['some users may be at a level too high', ['loglevel' => 1, 'log.condition' => ['matches' => [['users' => ['bob'], 'loglevel' => 3]]]], false],
		['conditions that are no lists', ['log.condition' => ['apps' => 'admin_audit', 'matches' => 'x']], false],
		['a condition that is no list', ['log.condition' => 'x'], false],
	];
	foreach ($cases as [$name, $config, $passes]) {
		check($status($config)['level'] === $passes, $name, json_encode($config) . ' -> ' . json_encode($status($config)['level']));
	}

	check($status([])['nextCondition'] === 0 && $status(['log.condition' => ['apps' => ['files', 'dav']]])['nextCondition'] === 2
		&& $status(['log.condition' => ['apps' => [1 => 'files']]])['nextCondition'] === 0, 'the first free place in the list of apps, which names no app yet');

	finish();
}
