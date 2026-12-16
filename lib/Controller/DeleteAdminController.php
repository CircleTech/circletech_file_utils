<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Controller;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Delete\AuditStatus;
use OCA\CircleTechFileUtils\Delete\CopyFinisher;
use OCA\CircleTechFileUtils\Delete\DeleteWithVersions;
use OCA\CircleTechFileUtils\Delete\DiskFacts;
use OCA\CircleTechFileUtils\Delete\PendingCopies;
use OCA\CircleTechFileUtils\Delete\PendingCopy;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;

/** What the settings page shows of "Delete with versions and previews". Administrators only, as AdminController. */
class DeleteAdminController extends OCSController {
	/** At most this many groups answer a search. */
	private const GROUPS_SHOWN = 20;
	private const WAITING_SHOWN = 50;

	public function __construct(
		IRequest $request,
		private IConfig $config,
		private IGroupManager $groupManager,
		private DiskFacts $disks,
		private AuditStatus $audit,
		private PendingCopies $pending,
		private CopyFinisher $finisher,
		private ILockingProvider $locking,
		private IEventDispatcher $dispatcher,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Groups whose id or name contains the text, for the page's choice of allowed groups: "groups" as [{id, name}], at
	 * most GROUPS_SHOWN of them, and "more": true when there are others.
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v1/groups')]
	public function groups(string $search = ''): DataResponse {
		$found = array_values($this->groupManager->search(trim($search), self::GROUPS_SHOWN + 1));
		$groups = array_map(static fn (IGroup $g): array => ['id' => $g->getGID(), 'name' => $g->getDisplayName()], array_slice($found, 0, self::GROUPS_SHOWN));
		usort($groups, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
		return new DataResponse(['groups' => $groups, 'more' => count($found) > self::GROUPS_SHOWN]);
	}

	/**
	 * "storage": where Nextcloud keeps its files: "object" (object storage: no overwrite) or "local", then with the file
	 * systems of the data folder; "audit": whether Nextcloud records the uses of the tool.
	 *
	 * @psalm-suppress UndefinedClass \OC is defined by lib/base.php, which an analysis does not run
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v1/server-facts')]
	public function serverFacts(): DataResponse {
		// as Nextcloud decides it (NC:lib/private/Files/ObjectStore/PrimaryObjectStoreConfig.php, hasObjectStore)
		$object = $this->config->getSystemValue('objectstore', null) || $this->config->getSystemValue('objectstore_multibucket', null);
		$data = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
		return new DataResponse([
			'storage' => $object ? ['type' => 'object', 'places' => [], 'more' => 0] : ['type' => 'local'] + $this->disks->below($data),
			'audit' => $this->audit->read(),
		]);
	}

	/**
	 * The copies of deleted files that wait to be overwritten, and those of files that were not deleted whose hidden link
	 * the job cannot take off, or whose key it cannot put back: "total", and the oldest WAITING_SHOWN of them as "copies". A copy has "failed" after
	 * CopyFinisher::FAILED_AFTER failures in a row; "error" is one of its ERROR_ constants.
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v1/delete-pending')]
	public function waiting(): DataResponse {
		return new DataResponse([
			'total' => $this->pending->count(),
			'copies' => array_map(static fn (PendingCopy $copy): array => [
				'id' => $copy->id,
				'kind' => $copy->kind,
				'user' => $copy->userId,
				'fileId' => $copy->fileId,
				'link' => $copy->link,
				'createdAt' => $copy->createdAt,
				'failed' => $copy->attempts >= CopyFinisher::FAILED_AFTER,
				'error' => $copy->error === '' ? null : strstr($copy->error, ':', true),
				'deleted' => $copy->deleted,
			], $this->pending->oldest(self::WAITING_SHOWN)),
		]);
	}

	/**
	 * Ends the work on a copy that has failed: CopyFinisher::giveUp(). Not on a key that has to go back to its file: the
	 * job goes on trying, and off the list nobody would know of the only copy.
	 */
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/delete-pending/{id}', requirements: ['id' => '\d+'])]
	public function giveUp(int $id): DataResponse {
		$copy = $this->pending->get($id) ?? throw new OCSNotFoundException($this->l->t('This copy no longer waits.'));
		if ($copy->attempts < CopyFinisher::FAILED_AFTER || str_starts_with($copy->error, CopyFinisher::ERROR_KEY . ':')) {
			return new DataResponse(['message' => $this->l->t('The hourly job has not finished with this copy yet.')], Http::STATUS_CONFLICT);
		}
		$slot = DeleteWithVersions::slot($copy->fileId);
		try {
			$this->locking->acquireLock($slot, ILockingProvider::LOCK_EXCLUSIVE, 'give up a copy of file ' . $copy->fileId);
		} catch (LockedException) {
			return new DataResponse(['message' => $this->l->t('The hourly job has not finished with this copy yet.')], Http::STATUS_CONFLICT);
		}
		$context = ['app' => Application::APP_ID, 'by' => $this->userSession->getUser()?->getUID() ?? '', 'user' => $copy->userId, 'link' => $copy->link, 'run' => $copy->runId];
		try {
			$result = $this->finisher->giveUp($copy);
		} catch (\Throwable $e) {
			$this->logger->error('{by} could not delete a copy of a file that {user} deleted', $context + ['exception' => $e]);
			return new DataResponse(['message' => $this->l->t('The copy could not be deleted. The server\'s log says why.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		} finally {
			$this->locking->releaseLock($slot, ILockingProvider::LOCK_EXCLUSIVE);
		}
		$this->logger->warning($result === CopyFinisher::DELETED ? '{by} deleted a copy of a file that {user} deleted without overwriting it' : '{by} took a copy off the list of those that wait to be overwritten', $context);
		$this->dispatcher->dispatchTyped(new CriticalActionPerformedEvent($result === CopyFinisher::DELETED
			? 'Run %s: a copy deleted without overwriting by "%s"' : 'Run %s: a copy taken off the list, not deleted, by "%s"', [$copy->runId, $context['by']]));
		return new DataResponse([]);
	}
}
