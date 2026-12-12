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
use OCA\CircleTechFileUtils\Http\Query;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCA\CircleTechFileUtils\Tails\TailReader;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * The last bytes of every file with one extension in a folder, in one request, for clients whose files keep an
 * index at their end.
 */
class TailsController extends OCSController {
	/** files in one answer, and ids in one request */
	public const MAX_FILES = 200;
	public const MAX_TAIL_BYTES = 4 * 1024 * 1024;
	/** tail bytes in one answer; a page always holds at least one file */
	public const MAX_ANSWER_BYTES = 16 * 1024 * 1024;
	/** after this, no further file is read and the page ends; below the 60 s that proxies commonly allow */
	public const MAX_SECONDS = 25;

	public function __construct(
		IRequest $request,
		private AppSettings $settings,
		private IRootFolder $rootFolder,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Files of the folder (not of its subfolders) whose name ends in ".<extension>", ordered by file id, from the
	 * first id after `after`; with `ids`, only those files. `next` is the id to pass as `after` for the next page,
	 * or null after the last page. With `ids`, `missing` lists the requested ids that are not such a file of the
	 * folder (the same list on every page).
	 *
	 * Each file is locked for reading while its record and tail are read, so they belong together. A file that
	 * cannot be read carries an `error` instead of `data`: `download-forbidden` (a share without download),
	 * `locked`, `changed` (changed while being read), `gone` (listed, but not on the storage), `not-seekable` or
	 * `read-failed`.
	 *
	 * The parameters are typed `mixed` and checked by Query, so a bad value gets a 400 that says why.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/tails')]
	public function tails(mixed $path = null, mixed $extension = null, mixed $bytes = null, mixed $after = null, mixed $ids = null): DataResponse {
		if (!$this->settings->isEnabled(AppSettings::FEATURE_TAILS)) {
			return (new DataResponse(['error' => 'off', 'message' => $this->l->t('The administrator has switched Folder tails off.')], Http::STATUS_FORBIDDEN))
				->addHeader(AppSettings::OFF_HEADER, AppSettings::OFF_VALUE);
		}
		$path = Query::path($path, $this->l);
		$extension = Query::text($extension, 'extension', $this->l);
		if (preg_match('/^[A-Za-z0-9_-]{1,32}\z/', $extension) !== 1) {
			throw new OCSBadRequestException($this->l->t('The extension must be 1 to 32 letters, digits, "_" or "-", without the dot.'));
		}
		$bytes = Query::count($bytes, 'bytes', $this->l) ?? 65536;
		if ($bytes < 1 || $bytes > self::MAX_TAIL_BYTES) {
			throw new OCSBadRequestException($this->l->t('The number of bytes must be between 1 and %d.', [self::MAX_TAIL_BYTES]));
		}
		$after = Query::count($after, 'after', $this->l) ?? 0;
		// present but empty: no file wanted (a client that found no changed file), not every file
		$ids = $ids === '' ? [] : Query::idList($ids, 'ids', self::MAX_FILES, $this->l);
		$deadline = hrtime(true) / 1e9 + self::MAX_SECONDS;

		$folder = $this->userNode($path);
		if (!$folder instanceof Folder) {
			throw new OCSBadRequestException($this->l->t('The path is not a folder.'));
		}
		if (!$folder->isReadable()) {
			throw new OCSForbiddenException($this->l->t('You may not read this folder.'));
		}

		$suffix = '.' . strtolower($extension);
		$wanted = $ids === null ? null : array_flip($ids);
		$candidates = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof File && str_ends_with(strtolower($node->getName()), $suffix)
				&& ($wanted === null || isset($wanted[$node->getId()]))) {
				$candidates[] = $node;
			}
		}
		usort($candidates, static fn (File $a, File $b): int => $a->getId() <=> $b->getId());
		$answer = [];
		if ($wanted !== null) {
			foreach ($candidates as $file) {
				unset($wanted[$file->getId()]);
			}
			$answer['missing'] = array_keys($wanted);
		}

		$files = [];
		$answerBytes = 0;
		$next = null;
		$last = null;
		foreach ($candidates as $file) {
			if ($file->getId() <= $after) {
				continue;
			}
			$cost = min($bytes, max(0, (int)$file->getSize()));
			if ($files !== [] && (count($files) >= self::MAX_FILES || $answerBytes + $cost > self::MAX_ANSWER_BYTES
				|| hrtime(true) / 1e9 >= $deadline)) {
				$next = $last;
				break;
			}
			$entry = $this->tailOf($file, $bytes);
			$answerBytes += isset($entry['data']) ? $entry['length'] : 0;
			$files[] = $entry;
			$last = $file->getId();
		}
		return new DataResponse(['files' => $files, 'next' => $next] + $answer);
	}

	/** @return array<string, mixed> */
	private function tailOf(File $file, int $bytes): array {
		$entry = ['id' => $file->getId(), 'name' => $file->getName()];
		try {
			$file->lock(ILockingProvider::LOCK_SHARED);
		} catch (LockedException) {
			return $entry + ['error' => 'locked'];
		}
		try {
			$fresh = FileRecord::lookUp($file);
			if (!ContentAccess::canSeeContent($fresh)) {
				return $entry + ['error' => 'download-forbidden'];
			}
			$fresh = FileRecord::refreshed($fresh);
			$size = (int)$fresh->getSize();
			$entry += ['etag' => $fresh->getEtag(), 'size' => $size, 'mtime' => $fresh->getMTime()];
			$stream = $fresh->fopen('rb');
			if (!is_resource($stream)) {
				return $entry + ['error' => 'read-failed'];
			}
			try {
				$tail = TailReader::read($stream, $size, $bytes);
			} finally {
				fclose($stream);
			}
			return $entry + [
				'offset' => $tail['offset'],
				'length' => strlen($tail['data']),
				'data' => base64_encode($tail['data']),
			];
		} catch (ReadException $e) {
			$this->logger->warning('Tail of file {id} not read: {reason}', ['id' => $file->getId(), 'reason' => $e->getMessage()]);
			return $entry + ['error' => match ($e->getCode()) {
				ReadException::SEEK => 'not-seekable',
				ReadException::GONE => 'gone',
				default => 'changed',
			}];
		} catch (LockedException) {
			return $entry + ['error' => 'locked'];
		} catch (NotFoundException) {
			// deleted, or another file now at its path, since the listing
			return $entry + ['error' => 'changed'];
		} catch (\Throwable $e) {
			$this->logger->warning('Tail of file {id} not read', ['id' => $file->getId(), 'exception' => $e]);
			return $entry + ['error' => 'read-failed'];
		} finally {
			$file->unlock(ILockingProvider::LOCK_SHARED);
		}
	}

	private function userNode(string $path): Node {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSForbiddenException();
		}
		try {
			return $this->rootFolder->getUserFolder($user->getUID())->get(ltrim($path, '/'));
		} catch (NotFoundException|NotPermittedException) {
			// NotPermittedException: an invalid path, such as one leaving the user's files
			throw new OCSNotFoundException($this->l->t('Nothing at this path.'));
		}
	}
}
