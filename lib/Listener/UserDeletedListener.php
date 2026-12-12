<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Listener;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Db\RuleMapper;
use OCA\CircleTechFileUtils\Filter\RuleRepository;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * A deleted account leaves every rule's exempt list, so that a new account that later takes the same id inherits
 * nothing; where it created or last changed a rule, the rule marks that account as deleted, so that the page does not
 * name a new account with the same id as the author. After the deletion, not before: a deletion can still fail before it is done
 * (NC:lib/private/User/User.php:267-281, :334). Errors are logged, never thrown, and it can run twice: Nextcloud
 * repeats the event for a deletion that did not finish (NC:lib/private/User/BackgroundJobs/CleanupDeletedUsers.php).
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private RuleMapper $rules,
		private RuleRepository $repository,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		try {
			$all = $this->rules->findAll();
		} catch (\Throwable $e) {
			$this->logger->error('Cannot read the folder rules to remove the deleted account {uid} from them', ['app' => Application::APP_ID, 'uid' => $uid, 'exception' => $e]);
			return;
		}
		foreach ($all as $rule) {
			// one rule at a time: a failure on one leaves the others to be done
			try {
				// the rule keeps the id of its author, marked: an account that later takes the id is not the author
				$author = false;
				if ($rule->getCreatedBy() === $uid && !$rule->isCreatedByGone()) {
					$rule->setCreatedByGone(1);
					$author = true;
				}
				if ($rule->getUpdatedBy() === $uid && !$rule->isUpdatedByGone()) {
					$rule->setUpdatedByGone(1);
					$author = true;
				}
				$before = $rule->exemptAccountList();
				if (!in_array($uid, $before, true)) {
					if ($author) {
						// not a change of what the rule does: its time of change and the filter's cache stay
						$this->rules->update($rule);
					}
					continue;
				}
				$after = array_values(array_diff($before, [$uid]));
				$rule->setExemptAccounts($after === [] ? null : json_encode($after));
				$rule->setUpdatedAt($this->time->getTime());
				// no administrator made this change: the page shows its time without a name
				$rule->changedBy(null);
				$this->rules->update($rule);
				// at once, so that a failure on a later rule does not leave this change unseen for the cache's lifetime
				$this->repository->invalidate();
				$this->logger->warning('The deleted account {uid} was removed from the accounts exempt from the folder rule "{rule}" (id {id}): [{before}] -> [{after}]', [
					'app' => Application::APP_ID,
					'uid' => $uid,
					'rule' => $rule->getName(),
					'id' => $rule->getId(),
					'before' => implode(', ', $before),
					'after' => implode(', ', $after),
				]);
			} catch (\Throwable $e) {
				$this->logger->error('Cannot remove the deleted account {uid} from the folder rule "{rule}" (id {id}), or mark it there as gone', ['app' => Application::APP_ID, 'uid' => $uid, 'rule' => $rule->getName(), 'id' => $rule->getId(), 'exception' => $e]);
			}
		}
	}
}
