<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Controller;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Files\ContentAccess;
use OCA\CircleTechFileUtils\Files\FileRecord;
use OCA\CircleTechFileUtils\Files\ReadException;
use OCA\CircleTechFileUtils\Hash\RangeHasher;
use OCA\CircleTechFileUtils\Http\Query;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/** A hash of a byte range of a file, computed by the server, so a client can check a large file without downloading it. */
class HashController extends OCSController {
	/**
	 * A request stops reading after this. Below the 60 s that proxies commonly allow (nginx's fastcgi_read_timeout),
	 * so the answer reaches the client: Nextcloud keeps reading a file after the client went away, and a request cut
	 * by a proxy would hold the user's hash slot without answering.
	 */
	public const MAX_SECONDS = 25;

	public function __construct(
		IRequest $request,
		private AppSettings $settings,
		private IRootFolder $rootFolder,
		private IUserSession $userSession,
		private ILockingProvider $locking,
		private LoggerInterface $logger,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Hashes [offset, offset + length) of the file; without `length`, to its end. A request stops reading after
	 * MAX_SECONDS and answers the length it reached, with `complete` false; the hash is of that shorter range. The
	 * range is hashed as data of its own, so the QuickXorHash digests of consecutive ranges can be joined.
	 *
	 * One hash per user runs at a time (429 otherwise). The file is locked for reading meanwhile, so deletes, moves
	 * and overwrites of it are refused, and the hash belongs to the ETag answered.
	 *
	 * The parameters are typed `mixed` and checked by Query, so a bad value gets a 400 that says why.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/hash')]
	public function hash(mixed $path = null, mixed $algo = null, mixed $offset = null, mixed $length = null): DataResponse {
		if (!$this->settings->isEnabled(AppSettings::FEATURE_HASH)) {
			return $this->refusal(Http::STATUS_FORBIDDEN, 'off', $this->l->t('The administrator has switched Range hash off.'))
				->addHeader(AppSettings::OFF_HEADER, AppSettings::OFF_VALUE);
		}
		$path = Query::path($path, $this->l);
		$algo = Query::text($algo, 'algo', $this->l);
		if (!in_array($algo, RangeHasher::ALGORITHMS, true)) {
			throw new OCSBadRequestException($this->l->t('Unknown algorithm. Known: %s.', [implode(', ', RangeHasher::ALGORITHMS)]));
		}
		$offset = Query::count($offset, 'offset', $this->l) ?? 0;
		$length = Query::count($length, 'length', $this->l);
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSForbiddenException();
		}
		try {
			$file = $this->rootFolder->getUserFolder($user->getUID())->get(ltrim($path, '/'));
		} catch (NotFoundException|NotPermittedException) {
			// NotPermittedException: an invalid path, such as one leaving the user's files
			throw new OCSNotFoundException($this->l->t('Nothing at this path.'));
		}
		if (!$file instanceof File) {
			throw new OCSBadRequestException($this->l->t('The path is not a file.'));
		}

		// the lock key column holds 64 characters
		$slot = 'circletech_file_utils/hash/' . md5($user->getUID());
		try {
			$this->locking->acquireLock($slot, ILockingProvider::LOCK_EXCLUSIVE, 'range hash of user ' . $user->getUID());
		} catch (LockedException) {
			$busy = $this->refusal(Http::STATUS_TOO_MANY_REQUESTS, 'busy', $this->l->t('Another Range hash request of yours is running. Try again when it has finished.'));
			$busy->addHeader('Retry-After', (string)self::MAX_SECONDS);
			return $busy;
		}
		try {
			return $this->hashLocked($file, $algo, $offset, $length);
		} finally {
			$this->locking->releaseLock($slot, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function hashLocked(File $file, string $algo, int $offset, ?int $length): DataResponse {
		$deadline = hrtime(true) / 1e9 + self::MAX_SECONDS;
		try {
			$file->lock(ILockingProvider::LOCK_SHARED);
		} catch (LockedException) {
			return $this->refusal(Http::STATUS_LOCKED, 'locked', $this->l->t('The file is being changed. Try again later.'));
		}
		try {
			$fresh = FileRecord::lookUp($file);
			if (!ContentAccess::canSeeContent($fresh)) {
				throw new OCSForbiddenException($this->l->t('This file is shared with you without the right to download it.'));
			}
			$fresh = FileRecord::refreshed($fresh);
			$size = (int)$fresh->getSize();
			$etag = $fresh->getEtag();
			$length ??= max(0, $size - $offset);
			if ($offset + $length > $size) {
				return $this->refusal(Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE, 'range',
					$this->l->t('The range ends after the end of the file, whose size is %s.', [(string)$size]), ['size' => $size, 'etag' => $etag]);
			}
			$stream = $fresh->fopen('rb');
			if (!is_resource($stream)) {
				return $this->refusal(Http::STATUS_INTERNAL_SERVER_ERROR, 'read-failed', $this->l->t('The file could not be read.'));
			}
			try {
				$result = RangeHasher::hash($stream, $algo, $offset, $length, $deadline);
			} finally {
				fclose($stream);
			}
			return new DataResponse([
				'algorithm' => $algo,
				'offset' => $offset,
				'length' => $result['length'],
				'complete' => $result['complete'],
				'hash' => $result['hash'],
				'etag' => $etag,
				'size' => $size,
			]);
		} catch (ReadException $e) {
			if ($e->getCode() === ReadException::GONE) {
				// as WebDAV GET answers a file its storage does not have
				$this->logger->warning('Range hash of file {id}: {reason}', ['id' => $file->getId(), 'reason' => $e->getMessage()]);
				return $this->refusal(Http::STATUS_SERVICE_UNAVAILABLE, 'gone', $this->l->t('Nextcloud lists this file, but its storage does not have it.'));
			}
			if ($e->getCode() === ReadException::SEEK) {
				return $this->refusal(Http::STATUS_NOT_IMPLEMENTED, 'not-seekable',
					$this->l->t('The storage of this file cannot read from the middle of a file.'));
			}
			$this->logger->warning('Range hash of file {id}: {reason}', ['id' => $file->getId(), 'reason' => $e->getMessage()]);
			return $this->refusal(Http::STATUS_CONFLICT, 'changed', $this->l->t('The file changed while it was being read.'));
		} catch (LockedException) {
			return $this->refusal(Http::STATUS_LOCKED, 'locked', $this->l->t('The file is being changed. Try again later.'));
		} catch (NotFoundException) {
			return $this->refusal(Http::STATUS_CONFLICT, 'changed', $this->l->t('The file changed while it was being read.'));
		} finally {
			$file->unlock(ILockingProvider::LOCK_SHARED);
		}
	}

	/** @param array<string, mixed> $extra */
	private function refusal(int $status, string $error, string $message, array $extra = []): DataResponse {
		return new DataResponse(['error' => $error, 'message' => $message] + $extra, $status);
	}
}
