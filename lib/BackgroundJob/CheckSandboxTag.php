<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\BackgroundJob;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Sandbox\SandboxTag;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Once a day: warns of a stored Sandbox tag that cannot work as Kraken means it: text that is no tag id or the tag of
 * a folder rule (only a write around the API, or a rule created while the id was stored, stores either), an id that
 * names no tag, or a tag on more files and folders than are read.
 */
class CheckSandboxTag extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private SandboxTag $sandbox,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
	}

	protected function run($argument): void {
		// a background-job worker keeps the app config it read first
		$this->sandbox->forget();
		$state = $this->sandbox->state();
		if ($state['state'] === SandboxTag::INVALID) {
			$this->logger->warning('The stored Sandbox tag (sandbox_tag_id) "{value}" is not a tag id: Files shows no Sandbox warning, and folder rules may take any tag', [
				'app' => Application::APP_ID,
				'value' => $state['stored'],
			]);
		}
		if ($state['state'] === SandboxTag::MISSING) {
			$this->logger->warning('The stored Sandbox tag (sandbox_tag_id) {tag} does not exist: Files shows no Sandbox warning', [
				'app' => Application::APP_ID,
				'tag' => $state['tagId'],
			]);
		}
		$rule = $this->sandbox->storedRule();
		if ($rule !== null) {
			$this->logger->warning('The folder rule "{rule}" (id {id}) uses the stored Sandbox tag {tag}, which no folder rule may use: delete the rule, or take the tag off its folders in Files', [
				'app' => Application::APP_ID,
				'rule' => $rule->getName(),
				'id' => $rule->getId(),
				'tag' => $state['tagId'],
			]);
		}
		if ($this->sandbox->rootsCut()) {
			$this->logger->warning('The Sandbox tag {tag} is on {count} or more files and folders, and only the first {count} are read: Files may show no Sandbox warning in some Team folders', [
				'app' => Application::APP_ID,
				'tag' => $state['tagId'],
				'count' => SandboxTag::ROOTS_READ,
			]);
		}
	}
}
