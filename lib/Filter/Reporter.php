<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use OCA\CircleTechFileUtils\Db\Violation;
use OCA\CircleTechFileUtils\Db\ViolationMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/** Records a rule violation: a row in the violations list and a line in the Nextcloud log. */
class Reporter {
	/** @var array<string, true> what this request already reported */
	private array $reported = [];

	public function __construct(
		private ViolationMapper $mapper,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	public function record(ActiveRule $rule, ?string $userId, string $path, string $code, bool $refused, ?string $reason, ?string $nameKind, ?string $detected): void {
		$key = $rule->id . '|' . $path . '|' . $code . '|' . ($refused ? 1 : 0);
		if (isset($this->reported[$key])) {
			return; // the WebDAV check and the storage check of one request see the same file
		}
		$this->reported[$key] = true;
		$slash = strrpos($path, '/');
		$v = new Violation();
		$v->setCreatedAt($this->time->getTime());
		$v->setRuleId($rule->id);
		$v->setRuleName(mb_substr($rule->name, 0, 200));
		$v->setUserId($userId);
		$v->setPath($path);
		$v->setFileName(mb_substr($slash === false ? $path : substr($path, $slash + 1), 0, 250));
		$v->setNameKind($nameKind);
		$v->setDetected($detected);
		$v->setCode($code);
		$v->setRefused($refused ? 1 : 0);
		$v->setReason($reason);
		try {
			$this->mapper->insert($v);
		} catch (\Throwable $e) {
			$this->logger->error('Cannot record a rule violation', ['app' => 'circletech_file_utils', 'exception' => $e]);
		}
		$this->logger->warning(
			sprintf('Folder rule "%s" %s "%s" (%s%s%s)', $rule->name, $refused ? 'refused' : 'let through', $path, $code,
				$detected !== null ? ', content ' . $detected : '', $reason !== null ? ', ' . $reason : ''),
			['app' => 'circletech_file_utils', 'userId' => $userId],
		);
	}
}
