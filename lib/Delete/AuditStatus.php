<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\ILogger;

/**
 * Whether Nextcloud records the audit events this app sends: its Auditing app must be on, and the log level must let
 * entries of level "info" through, which the default one (warnings) does not.
 */
class AuditStatus {
	public const AUDIT_APP = 'admin_audit';

	public function __construct(
		private IAppManager $appManager,
		private IConfig $config,
	) {
	}

	/**
	 * "nextCondition": the first free place in the list log.condition.apps, for the command that lets the Auditing
	 * app's entries through without replacing an app the list already names.
	 *
	 * @return array{app: bool, level: bool, nextCondition: int}
	 */
	public function read(): array {
		$condition = $this->config->getSystemValue('log.condition', []);
		$condition = is_array($condition) ? $condition : [];
		$apps = is_array($condition['apps'] ?? null) ? $condition['apps'] : [];
		$next = 0;
		while (array_key_exists($next, $apps)) {
			$next++;
		}
		return [
			'app' => $this->appManager->isEnabledForAnyone(self::AUDIT_APP),
			'level' => self::passes($this->config->getSystemValue('loglevel', ILogger::WARN), $condition, $apps),
			'nextCondition' => $next,
		];
	}

	/**
	 * Whether entries of level "info" of the Auditing app pass, whoever the user and whatever the request
	 * (NC:lib/private/Log.php, getLogLevel). A condition for some users, some messages or a secret is not enough.
	 */
	private static function passes(mixed $level, array $condition, array $apps): bool {
		if (in_array(self::AUDIT_APP, $apps, true)) {
			return true;
		}
		foreach (is_array($condition['matches'] ?? null) ? $condition['matches'] : [] as $match) {
			if (!is_array($match)) {
				continue;
			}
			$named = isset($match['apps']);
			if ($named && !in_array(self::AUDIT_APP, (array)$match['apps'], true)) {
				continue;
			}
			// the first match that applies decides
			if (isset($match['users']) || isset($match['message']) || isset($match['shared_secret'])) {
				if ((int)($match['loglevel'] ?? ILogger::DEBUG) > ILogger::INFO) {
					return false;
				}
				continue;
			}
			return (int)($match['loglevel'] ?? ILogger::DEBUG) <= ILogger::INFO;
		}
		return is_numeric($level) && (int)$level <= ILogger::INFO;
	}
}
