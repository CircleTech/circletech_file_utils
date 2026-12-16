<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Controller;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Delete\CopyFinisher;
use OCA\CircleTechFileUtils\Delete\DeleteAccess;
use OCA\CircleTechFileUtils\Delete\DeleteRefused;
use OCA\CircleTechFileUtils\Delete\DeleteRun;
use OCA\CircleTechFileUtils\Delete\DeleteWithVersions;
use OCA\CircleTechFileUtils\Delete\PendingCopies;
use OCA\CircleTechFileUtils\Delete\TrashItems;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCSController;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/** Deletes a file together with its versions and previews, for the members of the groups an administrator chose. */
class DeleteController extends OCSController {
	public function __construct(
		IRequest $request,
		private AppSettings $settings,
		private DeleteAccess $access,
		private DeleteWithVersions $delete,
		private TrashItems $trash,
		private PendingCopies $pending,
		private IRootFolder $rootFolder,
		private IUserSession $userSession,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Deletes the file with the id "fileId", or the one with the id "trashFileId" from the trash: one of the two, a JSON
	 * integer, read from the request as it came.
	 *
	 * The answer names the run ("id") and gives, for each kind of copy ("file", "version", "preview", "editor", "key"),
	 * how many had which "result": "overwritten"; "deleted" (not overwritten; "reason" says why); "pending" (the hourly
	 * job goes on with it); "left" (not deleted; in Nextcloud's log). "pending" counts those that wait.
	 * "versionsMayRemain": see DeleteRun::versionsMayRemain().
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/delete-with-versions')]
	public function deleteWithVersions(): DataResponse {
		$user = $this->user();
		$refused = $this->refuseUser($user);
		if ($refused !== null) {
			return $refused;
		}
		$given = array_intersect_key($this->request->getParams(), ['fileId' => true, 'trashFileId' => true]);
		$fileId = reset($given);
		if (count($given) !== 1 || !is_int($fileId) || $fileId < 1) {
			// TRANSLATORS: an error of the API; "fileId" and "trashFileId" are names in the request, not translated
			throw new OCSBadRequestException($this->l->t('Either "fileId" or "trashFileId" must be the number of a file.'));
		}
		$inTrash = isset($given['trashFileId']);
		try {
			$run = $inTrash ? $this->delete->deleteTrashed($user, $this->trash->find($user, $fileId))
				: $this->delete->delete($user, $this->file($user, $fileId));
		} catch (DeleteRefused $e) {
			return $this->refusal($e, $inTrash);
		}
		return new DataResponse(self::answer($run));
	}

	/**
	 * How many copies of a run still wait to be overwritten ("pending"), and how many of them have failed at least
	 * three times in a row ("failed"). 0 says that no copy waits, not that all were overwritten: an administrator can
	 * have deleted one as it was. It is also the answer for a run of another user and for one that never was.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/delete-with-versions/{id}', requirements: ['id' => '[0-9a-f]{32}'])]
	public function status(string $id): DataResponse {
		$uid = $this->user()->getUID();
		$pending = $failed = 0;
		foreach ($this->pending->ofRun($id) as $copy) {
			if ($copy->userId === $uid) {
				$pending++;
				$failed += $copy->attempts >= CopyFinisher::FAILED_AFTER ? 1 : 0;
			}
		}
		return new DataResponse(['id' => $id, 'pending' => $pending, 'failed' => $failed]);
	}

	private function user(): IUser {
		return $this->userSession->getUser() ?? throw new OCSForbiddenException();
	}

	private function refuseUser(IUser $user): ?DataResponse {
		if (!$this->settings->isEnabled(AppSettings::FEATURE_DELETE)) {
			return $this->error('off', $this->l->t('The administrator has switched "Delete with versions and previews" off.'), Http::STATUS_FORBIDDEN)
				->addHeader(AppSettings::OFF_HEADER, AppSettings::OFF_VALUE);
		}
		if ($this->settings->deleteGroupsInvalid() !== null) {
			return $this->error('groups-invalid', $this->l->t('The stored list of groups that may use this is not valid. Ask the administrator.'), Http::STATUS_FORBIDDEN);
		}
		return $this->access->allows($user) ? null
			: $this->error('not-allowed', $this->l->t('You are not in a group that may delete files with versions and previews.'), Http::STATUS_FORBIDDEN);
	}

	/** The user's own way to the file rather than a share of it, when there are several. */
	private function file(IUser $user, int $fileId): File {
		$nodes = $this->rootFolder->getUserFolder($user->getUID())->getById($fileId);
		if ($nodes === []) {
			throw new DeleteRefused(DeleteRefused::NOT_FOUND);
		}
		usort($nodes, static fn ($a, $b): int => [$a->getMountPoint()->getMountType() === 'shared', !$a->isDeletable()] <=> [$b->getMountPoint()->getMountType() === 'shared', !$b->isDeletable()]);
		return $nodes[0] instanceof File ? $nodes[0] : throw new DeleteRefused(DeleteRefused::FOLDER);
	}

	private function refusal(DeleteRefused $e, bool $inTrash): DataResponse {
		[$status, $message] = ($inTrash ? $this->trashRefusal($e) : null) ?? match ($e->reason) {
			DeleteRefused::NOT_FOUND => [Http::STATUS_NOT_FOUND, $this->l->t('There is no such file.')],
			DeleteRefused::FOLDER => [Http::STATUS_BAD_REQUEST, $this->l->t('This works with files only, not with folders.')],
			DeleteRefused::SHARED => [Http::STATUS_FORBIDDEN, $this->l->t('This file was shared with you, so you cannot delete its versions. Its owner may be able to.')],
			DeleteRefused::UNSUPPORTED => [Http::STATUS_FORBIDDEN, $this->l->t('This does not work in this kind of folder.')],
			DeleteRefused::NOT_DELETABLE => [Http::STATUS_FORBIDDEN, $this->l->t('You may not delete this file.')],
			DeleteRefused::END_TO_END => [Http::STATUS_FORBIDDEN, $this->l->t('This does not work in an end-to-end encrypted folder.')],
			DeleteRefused::LOCKING => [Http::STATUS_FORBIDDEN, $this->l->t('This needs file locking, which is off on this server.')],
			// TRANSLATORS: %s is the name of a folder beside the file, such as "report.v2"
			DeleteRefused::NAME_CLASH => [Http::STATUS_CONFLICT, $this->l->t('The folder "%s" is named like a version of this file, so Nextcloud would delete the versions of the files in it, too. Rename the folder first.', [$e->name])],
			DeleteRefused::BUSY => [Http::STATUS_LOCKED, $this->l->t('Another deletion of this file has not finished. If it was interrupted, try again in an hour.')],
			DeleteRefused::LOCKED => [Http::STATUS_LOCKED, $this->l->t('The file is in use. It was not deleted.')],
			DeleteRefused::CHANGED => [Http::STATUS_CONFLICT, $this->l->t('The file was changed, renamed or moved at the same time. It was not deleted.')],
			DeleteRefused::MOVED => [Http::STATUS_CONFLICT, $this->l->t('The file was moved instead of being deleted, possibly to the trash.')],
			DeleteRefused::STOPPED => [Http::STATUS_CONFLICT, $this->l->t('The file was not deleted. Another app may have stopped it.')],
			DeleteRefused::UNKNOWN => [Http::STATUS_INTERNAL_SERVER_ERROR, $this->l->t('The server failed while it deleted the file. Check whether the file is still there.')],
			default => [Http::STATUS_INTERNAL_SERVER_ERROR, $this->l->t('The file was not deleted, because its versions and previews could not be prepared. The server\'s log says why.')],
		};
		$more = [];
		if ($e->versionsDeleted > 0) {
			// Nextcloud deletes the versions of a file in the trash before the file; an old version can also expire meanwhile
			$message .= ' ' . $this->l->n('%n of its older versions is already deleted.', '%n of its older versions are already deleted.', $e->versionsDeleted);
			$more['versionsDeleted'] = $e->versionsDeleted;
		}
		if ($e->keyMissing) {
			$message .= ' ' . $this->l->t('It cannot be opened at the moment, because its encryption key is missing. The server tries every hour to put it back; the administrator can find the reason in the server\'s log.');
			$more['keyMissing'] = true;
		}
		return new DataResponse(['error' => $e->reason, 'message' => $message] + $more, $status);
	}

	/** @return ?array{int, string} where a file in the trash needs other words */
	private function trashRefusal(DeleteRefused $e): ?array {
		return match ($e->reason) {
			DeleteRefused::NOT_FOUND => [Http::STATUS_NOT_FOUND, $this->l->t('There is no such file in the trash. A file inside a deleted folder cannot be deleted this way.')],
			DeleteRefused::NOT_DELETABLE => [Http::STATUS_FORBIDDEN, $this->l->t('You may not delete this file from the trash.')],
			DeleteRefused::CHANGED, DeleteRefused::MOVED => [Http::STATUS_CONFLICT, $this->l->t('The file is no longer in the trash. Somebody may have restored it.')],
			// TRANSLATORS: %s is the name of a folder, such as "report.v2"
			DeleteRefused::NAME_CLASH => [Http::STATUS_CONFLICT, $this->l->t('The folder "%s" is named like a version of this file, so Nextcloud would delete the versions of the files in it, too. Restore this file, rename that folder if it is still there, and delete the file again.', [$e->name])],
			DeleteRefused::LONG_NAME => [Http::STATUS_CONFLICT, $this->l->t('The name of this file is so long that Nextcloud shortened it or its versions\' names in the trash, so they cannot be found for certain. Only emptying the whole trash deletes them, without overwriting them.')],
			default => null,
		};
	}

	private function error(string $code, string $message, int $status): DataResponse {
		return new DataResponse(['error' => $code, 'message' => $message], $status);
	}

	/** @return array<string, mixed> */
	private static function answer(DeleteRun $run): array {
		$groups = [];
		$pending = 0;
		foreach ($run->copies as $copy) {
			$key = $copy->kind . '|' . $copy->result . '|' . $copy->only;
			$groups[$key] ??= ['kind' => $copy->kind, 'result' => $copy->result, 'count' => 0] + ($copy->only === '' ? [] : ['reason' => $copy->only]);
			$groups[$key]['count']++;
			$pending += $copy->result === CopyFinisher::PENDING ? 1 : 0;
		}
		return ['id' => $run->id, 'copies' => array_values($groups), 'pending' => $pending] + ($run->versionsMayRemain() ? ['versionsMayRemain' => true] : []);
	}
}
