<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Compose;

use OC\Files\Filesystem;
use OC\Files\Storage\Local;
use OC\Files\View;
use OCA\CircleTechFileUtils\Check\StreamByteSource;
use OCA\CircleTechFileUtils\Check\ZipDirectory;
use OCA\CircleTechFileUtils\Files\ContentAccess;
use OCA\CircleTechFileUtils\Files\FileRecord;
use OCA\CircleTechFileUtils\Files\ReadException;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCA\DAV\Connector\Sabre\Exception\FileLocked;
use OCA\DAV\Connector\Sabre\Exception\Forbidden as DavForbidden;
use OCA\DAV\Connector\Sabre\Exception\UnsupportedMediaType;
use OCA\DAV\Connector\Sabre\File as DavFile;
use OCA\DAV\Connector\Sabre\MtimeSanitizer;
use OCP\Encryption\IManager as EncryptionManager;
use OCP\Files\File;
use OCP\Files\ForbiddenException;
use OCP\Files\InvalidContentException;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\InsufficientStorage;
use Sabre\DAV\Exception\NotImplemented;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\PreconditionFailed;
use Sabre\DAV\Exception\RequestedRangeNotSatisfiable;
use Sabre\DAV\Exception\ServiceUnavailable;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Compose: replaces a file with a new one built from byte ranges of the file itself and of the request body, so a
 * client changes a large file by uploading only what differs (the end of a container whose name changed, say).
 *
 * PATCH of a file with `Content-Type: application/vnd.circletech.compose`, `If-Match` (the file's ETag),
 * `X-CFU-Expected-Size` (its size as the client saw it) and `X-CFU-Compose` (the manifest, see Manifest).
 *
 * The old file is only read until the end: the new file is written to a part file beside it and moved onto it, in
 * the steps and with the hooks of a WebDAV upload that overwrites a file (apps/dav/lib/Connector/Sabre/File.php,
 * put()): versions, activity, the audit log and storage wrappers such as the folder filter see an ordinary write.
 * The move replaces the old file as an upload's does.
 */
class ComposePlugin extends ServerPlugin {
	public const CONTENT_TYPE = 'application/vnd.circletech.compose';
	public const MAX_BODY_BYTES = 16 * 1024 * 1024;
	/** the last entry of a CryptoCult container; everything before it is the container's data */
	private const CONTAINER_HEADER = 'header.pgp';
	/** the wait suggested to a user whose other compose is still running */
	private const RETRY_AFTER_SECONDS = 5;

	private ?Server $server = null;
	/** the answer this request got because compose is switched off */
	private ?NotImplemented $offAnswer = null;

	public function __construct(
		private AppSettings $settings,
		private ComposeInProgress $inProgress,
		private PartFileLedger $ledger,
		private EncryptionManager $encryption,
		private IUserSession $userSession,
		private ILockingProvider $locking,
		private IConfig $config,
		private LoggerInterface $logger,
		private IL10N $l,
	) {
	}

	public function initialize(Server $server): void {
		$this->server = $server;
		// before core's checksum plugin (priority 100), which up to Nextcloud 33 takes every PATCH of a file
		$server->on('method:PATCH', [$this, 'httpPatch'], 90);
		// before Nextcloud's exception logger (10) and Sabre's (CorePlugin, 100), which logs every 5xx as an error
		$server->on('exception', [$this, 'onException'], 5);
	}

	/** The answer of a switched-off compose is not a fault: the event stops here for it, and for nothing else. */
	public function onException(\Throwable $e): ?bool {
		return $e === $this->offAnswer ? false : null;
	}

	/**
	 * The lock a user's compose holds while it runs; the sweep takes it too, so it never removes the part file of a
	 * compose that is still running. The lock key column holds 64 characters.
	 */
	public static function userSlot(string $userId): string {
		return 'circletech_file_utils/compose/' . md5($userId);
	}

	public function getPluginName(): string {
		return 'circletech_file_utils_compose';
	}

	/** @return bool|null false when the request was a compose and is answered; null leaves it to other plugins */
	public function httpPatch(RequestInterface $request, ResponseInterface $response): ?bool {
		$type = strtolower(trim(explode(';', (string)$request->getHeader('Content-Type'))[0]));
		if ($type !== self::CONTENT_TYPE || $this->server === null) {
			return null;
		}
		if (!$this->settings->isEnabled(AppSettings::FEATURE_COMPOSE)) {
			// Sabre adds an exception's headers to those already set on the response
			// (NC:apps/dav/lib/Connector/Sabre/Server.php, start())
			$response->setHeader(AppSettings::OFF_HEADER, AppSettings::OFF_VALUE);
			$this->offAnswer = new NotImplemented($this->l->t('The administrator has switched Compose off.'));
			throw $this->offAnswer;
		}
		$node = $this->server->tree->getNodeForPath($request->getPath());
		if (!$node instanceof DavFile) {
			throw new BadRequest($this->l->t('Compose works on files only.'));
		}
		$file = $node->getNode();
		$user = $this->userSession->getUser();
		if (!$file instanceof File || $user === null) {
			throw new BadRequest($this->l->t('Compose works on files only.'));
		}

		// the request, before anything is read
		$ifMatch = (string)$request->getHeader('If-Match');
		if (preg_match('/^"[^"*]+"\z/', $ifMatch) !== 1) {
			throw new BadRequest($this->l->t('An If-Match header with the file\'s ETag is required.'));
		}
		$expectedSize = $this->number($request, 'X-CFU-Expected-Size', true);
		$mtime = $this->mtime($request);
		$length = $request->getHeader('Content-Length');
		if ($length === null || preg_match('/^\d{1,18}\z/', $length) !== 1) {
			throw new BadRequest($this->l->t('A Content-Length header is required.'));
		}
		$length = (int)$length;
		if ($length > self::MAX_BODY_BYTES) {
			throw new BadRequest($this->l->n('The body may hold at most %n byte.', 'The body may hold at most %n bytes.', self::MAX_BODY_BYTES));
		}
		try {
			$manifest = Manifest::parse((string)$request->getHeader('X-CFU-Compose'), $length);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequest($this->manifestError($e));
		}

		// the file, the folder and the storage
		if (!$file->isReadable() || !$file->isUpdateable()) {
			throw new Forbidden($this->l->t('Compose needs the right to read and to change the file.'));
		}
		if (!ContentAccess::canSeeContent($file)) {
			throw new Forbidden($this->l->t('This file is shared with you without the right to download it.'));
		}
		$view = Filesystem::getView();
		$path = $view?->getRelativePath($file->getPath());
		if ($view === null || $path === null) {
			throw ComposeRefused::refuse($response, ComposeRefused::STORAGE, $this->l->t('This file is outside your files.'));
		}
		[$storage, $internal] = $view->resolvePath($path);
		if (!$storage instanceof IStorage || !$storage->instanceOfStorage(Local::class)) {
			throw ComposeRefused::refuse($response, ComposeRefused::STORAGE, $this->l->t('Compose works on local storage only.'));
		}
		if (!$this->config->getSystemValueBool('part_file_in_storage', true)) {
			throw ComposeRefused::refuse($response, ComposeRefused::STORAGE, $this->l->t('Compose writes a temporary file beside the file, which this server is set not to do.'));
		}
		// without file locks nothing keeps the file from changing while it is copied
		if (!$this->config->getSystemValueBool('filelocking.enabled', true)) {
			throw ComposeRefused::refuse($response, ComposeRefused::LOCKING, $this->l->t('Compose needs file locking, which is off on this server.'));
		}
		if ($this->encryption->isEnabled() || $file->isEncrypted()) {
			throw ComposeRefused::refuse($response, ComposeRefused::ENCRYPTED, $this->l->t('Compose does not work with server-side encryption.'));
		}
		// every folder up to the user's own root, /<user>/files
		for ($parent = $file->getParent(); ; $parent = $parent->getParent()) {
			if ($parent->isEncrypted()) {
				throw ComposeRefused::refuse($response, ComposeRefused::E2EE, $this->l->t('Compose does not work in an end-to-end encrypted folder.'));
			}
			if (substr_count(rtrim($parent->getPath(), '/'), '/') <= 2) {
				break;
			}
		}
		$folder = dirname($path);
		// a part file beside the file, named as Nextcloud names its own, so the scanner and the trash bin skip it
		$partPath = rtrim($folder, '/') . '/' . hash('xxh128', basename($path)) . '.ocTransferId' . random_int(1, PHP_INT_MAX) . '.part';
		[$partStorage, $partInternal] = $view->resolvePath($partPath);
		if ($partStorage !== $storage) {
			throw ComposeRefused::refuse($response, ComposeRefused::STORAGE, $this->l->t('The folder of this file is on another storage (a share of a single file).'));
		}

		// one compose per user and one per file at a time, so a second one is answered before it writes a part file
		$userSlot = self::userSlot($user->getUID());
		try {
			$this->locking->acquireLock($userSlot, ILockingProvider::LOCK_EXCLUSIVE, 'compose by user ' . $user->getUID());
		} catch (LockedException) {
			$response->setStatus(429);
			$response->setHeader('Retry-After', (string)self::RETRY_AFTER_SECONDS);
			$response->setHeader('Content-Type', 'text/plain; charset=utf-8');
			$response->setBody($this->l->t('Another Compose of yours is running. Try again when it has finished.'));
			return false;
		}
		try {
			$fileSlot = 'circletech_file_utils/compose/f' . $file->getId();
			try {
				$this->locking->acquireLock($fileSlot, ILockingProvider::LOCK_EXCLUSIVE, 'compose of file ' . $file->getId());
			} catch (LockedException $e) {
				throw new FileLocked($this->l->t('Another Compose of this file is running.'), 0, $e);
			}
			try {
				// the body, whole, before the file is locked
				$body = fopen('php://temp', 'w+b');
				if ($body === false) {
					throw new Exception($this->l->t('Could not buffer the request body.'));
				}
				try {
					$received = stream_copy_to_stream($request->getBodyAsStream(), $body, $length + 1);
					if ($received !== $length) {
						throw new BadRequest($this->l->t('The body\'s length (%1$s) is not the one Content-Length gives (%2$s).', [(string)(int)$received, (string)$length]));
					}
					rewind($body);
					$etag = $this->composeLocked($file, $view, $path, $storage, $internal, $partPath, $partInternal,
						$user->getUID(), $manifest, $body, $ifMatch, $expectedSize, $mtime, $response);
				} finally {
					fclose($body);
				}
			} finally {
				$this->locking->releaseLock($fileSlot, ILockingProvider::LOCK_EXCLUSIVE);
			}
		} finally {
			$this->locking->releaseLock($userSlot, ILockingProvider::LOCK_EXCLUSIVE);
		}

		$response->setHeader('Content-Length', '0');
		$response->setHeader('ETag', '"' . $etag . '"');
		$response->setHeader('OC-ETag', '"' . $etag . '"');
		$response->setHeader('OC-FileId', (string)$node->getFileId());
		$response->setStatus(204);
		return false;
	}

	/**
	 * @param resource $body
	 * @return string the new ETag
	 */
	private function composeLocked(File $file, View $view, string $path, IStorage $storage, string $internal,
		string $partPath, string $partInternal, string $userId, Manifest $manifest, $body, string $ifMatch,
		int $expectedSize, ?int $mtime, ResponseInterface $response): string {
		try {
			$file->lock(ILockingProvider::LOCK_SHARED);
		} catch (LockedException $e) {
			throw new FileLocked($e->getMessage(), $e->getCode(), $e);
		}
		$held = ILockingProvider::LOCK_SHARED;
		$ledgerId = null;
		$partLive = false;
		$moveTried = false;
		try {
			// the part file must be both made and, when the compose fails, removed again. Asked only with the file locked:
			// isDeletable() asks the disk, and while a writer replaces the file, it is missing there for a moment
			// (NC:lib/private/Files/Storage/Local.php, rename()), which looks like a missing right
			if (!$view->isCreatable(dirname($path)) || !$view->isDeletable($path)) {
				throw ComposeRefused::refuse($response, ComposeRefused::PERMISSIONS, $this->l->t('Compose needs the right to create and delete files in the folder.'));
			}
			// the record, read again now that no writer can get in, and checked against what the caller saw
			$fresh = FileRecord::lookUp($file);
			if (!ContentAccess::canSeeContent($fresh)) {
				throw new Forbidden($this->l->t('This file is shared with you without the right to download it.'));
			}
			$fresh = FileRecord::refreshed($fresh);
			if ('"' . $fresh->getEtag() . '"' !== $ifMatch) {
				$response->setHeader('ETag', '"' . $fresh->getEtag() . '"');
				throw new PreconditionFailed($this->l->t('The file has changed since you read its ETag.'), 'If-Match');
			}
			$size = (int)$fresh->getSize();
			if ($size !== $expectedSize) {
				throw new Conflict($this->l->t('The file\'s size (%1$s) is not the expected size (%2$s).', [(string)$size, (string)$expectedSize]));
			}
			if ($manifest->oldEnd() > $size) {
				throw new RequestedRangeNotSatisfiable($this->l->t('An old range ends after the end of the file, whose size is %s.', [(string)$size]));
			}
			$free = $view->free_space(dirname($path));
			if (is_int($free) || is_float($free)) {
				if ($free >= 0 && $manifest->size() > $free) {
					throw new InsufficientStorage($this->l->t('Not enough free space for the new file.'));
				}
			}

			// the file as the storage has it, compared again before the move, for a writer that bypasses the locks
			$before = $storage->stat($internal);
			$old = $storage->fopen($internal, 'rb');
			if (!is_resource($old)) {
				throw new Exception($this->l->t('Could not open the file.'));
			}
			try {
				try {
					$this->guardContainer($old, $size, $manifest, $response);
				} catch (\RuntimeException $e) {
					// with the file locked, only a writer that bypasses the locks cuts it short
					throw new Conflict($this->l->t('The file could not be read to its end; it may have changed.'), 0, $e);
				}
				$ledgerId = $this->ledger->add($userId, $partPath, $path, time());
				$part = $storage->fopen($partInternal, 'wb');
				if (!is_resource($part)) {
					throw new Exception($this->l->t('Could not create the temporary file.'));
				}
				$partLive = true;
				try {
					RangeWriter::write($manifest, $old, $body, $part);
				} catch (ReadException $e) {
					fclose($part);
					throw $e;
				} catch (\RuntimeException $e) {
					fclose($part);
					throw new InsufficientStorage($this->l->t('Could not write the new file.'), 0, $e);
				}
				// fclose() returns true for any open stream, so a failed write shows in the size check below
				fclose($part);
			} finally {
				fclose($old);
			}
			if ((int)$storage->filesize($partInternal) !== $manifest->size()) {
				throw new Exception($this->l->t('The temporary file does not have the size the manifest gives.'));
			}
			$this->assertUnchanged($storage, $internal, $before);

			// as an upload that overwrites a file: the hooks, the exclusive lock, the move, the record
			$hookPath = $path;
			$this->inProgress->declineVersionOf($this->settings->composeStoresVersion() ? null : $fresh->getId());
			try {
				$run = $this->emitHooks($hookPath, false);
			} finally {
				$this->inProgress->declineVersionOf(null);
			}
			if (!$run) {
				throw new Exception($this->l->t('The server cancelled the write.'));
			}
			$file->changeLock(ILockingProvider::LOCK_EXCLUSIVE);
			$held = ILockingProvider::LOCK_EXCLUSIVE;
			$this->assertUnchanged($storage, $internal, $before);
			$moveTried = true;
			$moved = $storage->moveFromStorage($storage, $partInternal, $internal);
			if (!$moved || !$storage->file_exists($internal)) {
				throw new Exception($this->l->t('Could not replace the file with the new version.'));
			}
			$partLive = false;

			$storage->getUpdater()->update($internal);
			if ($mtime !== null && $view->touch($path, $mtime)) {
				$response->setHeader('X-OC-MTime', 'accepted');
			}
			// a new ETag for every compose: Nextcloud keeps the old one when the mtime is still the same second
			// (lib/private/Files/Cache/Scanner.php), and a client's If-Match must never pass against content it did not see
			$view->putFileInfo($path, ['upload_time' => time(), 'checksum' => '', 'etag' => uniqid()]);
			// and the folders again, so that a client that listed them before the line above sees them change
			$storage->getPropagator()->propagateChange($internal, time());
			$file->changeLock(ILockingProvider::LOCK_SHARED);
			$held = ILockingProvider::LOCK_SHARED;
			$this->emitHooks($hookPath, true);
			$after = $view->getFileInfo($path);
			if ($after === false) {
				throw new Exception($this->l->t('The new version was written, but its record could not be read.'));
			}
			return $after->getEtag();
		} catch (LockedException $e) {
			throw new FileLocked($e->getMessage(), $e->getCode(), $e);
		} catch (ReadException $e) {
			$this->logger->warning('Compose of file {id} stopped: {reason}', ['id' => $file->getId(), 'reason' => $e->getMessage()]);
			throw $e->getCode() === ReadException::SEEK
				? ComposeRefused::refuse($response, ComposeRefused::STORAGE, $this->l->t('The storage of this file cannot read from the middle of a file.'))
				: new Conflict($this->l->t('The file changed while it was being read.'));
		} catch (NotFoundException $e) {
			if ($moveTried) {
				throw new NotFound($this->l->t('The file is gone after it was replaced: %s', [$e->getMessage()]), 0, $e);
			}
			throw new Conflict($this->l->t('The file was deleted or replaced.'));
		} catch (ForbiddenException $e) {
			// as an upload maps the exceptions of storages and wrappers (File.php, convertToSabreException())
			throw new DavForbidden($e->getMessage(), $e->getRetry(), $e);
		} catch (InvalidContentException $e) {
			throw new UnsupportedMediaType($e->getMessage(), 0, $e);
		} catch (NotPermittedException|InvalidPathException $e) {
			throw new Forbidden($e->getMessage(), 0, $e);
		} catch (StorageNotAvailableException $e) {
			throw new ServiceUnavailable($this->l->t('The storage of this file is not available: %s', [$e->getMessage()]), 0, $e);
		} finally {
			try {
				$this->cleanUp($storage, $internal, $path, $partInternal, $partPath, $userId, $partLive, $moveTried, $before ?? false, $ledgerId);
			} finally {
				$file->unlock($held);
			}
		}
	}

	/**
	 * Removes the part file and its row after a compose. A failure here is logged and never replaces the answer.
	 *
	 * @param array|false $before the storage's stat() of the file before the copy
	 */
	private function cleanUp(IStorage $storage, string $internal, string $path, string $partInternal, string $partPath,
		string $userId, bool $partLive, bool $moveTried, array|false $before, ?int $ledgerId): void {
		$keepRow = false;
		$context = ['part' => $partPath, 'user' => $userId];
		try {
			if ($partLive && $moveTried && !self::sameFile($storage->stat($internal), $before)) {
				// the move failed after it touched the file: Local::rename() removes the target first, and when rename()
				// fails it copies, which can stop part way. The part file may now be the only complete copy, so it
				// stays, and its row goes so that the sweep leaves it alone
				$this->logger->error('A compose by {user} failed while it replaced {file}, which is now missing or changed; its new content is kept in {part}', $context + ['file' => $path]);
			} elseif ($partLive && !$storage->unlink($partInternal) && $storage->file_exists($partInternal)) {
				$keepRow = true;
				$this->logger->warning('A compose by {user} could not remove its part file {part}; the hourly sweep tries again', $context);
			}
		} catch (\Throwable $e) {
			$keepRow = true;
			$this->logger->warning('A compose by {user} could not remove its part file {part}; the hourly sweep tries again', $context + ['exception' => $e]);
		}
		if ($ledgerId !== null && !$keepRow) {
			try {
				$this->ledger->remove($ledgerId);
			} catch (\Throwable $e) {
				$this->logger->warning('A compose by {user} could not remove its row for {part}', $context + ['exception' => $e]);
			}
		}
	}

	/**
	 * A CryptoCult container keeps its data before its last entry; a compose may replace that entry and what follows
	 * it, but must keep everything before it in place. A container whose last entry cannot be found is refused.
	 *
	 * @param resource $old
	 */
	private function guardContainer($old, int $size, Manifest $manifest, ResponseInterface $response): void {
		$dir = ZipDirectory::read(new StreamByteSource($old, $size), true, self::CONTAINER_HEADER);
		if ($dir === null || !$dir->hasName(self::CONTAINER_HEADER)) {
			return; // not a container
		}
		if ($dir->offset === null || !$manifest->keepsPrefix($dir->offset)) {
			throw ComposeRefused::refuse($response, ComposeRefused::CONTAINER, $this->l->t('This file has the form of a CryptoCult container: the new file must start with all of its data, unchanged.'));
		}
	}

	/**
	 * The file must still be the one the compose read: a writer that bypasses Nextcloud's locks (another program on
	 * local external storage, a server without file locking) changes its size, mtime or inode.
	 *
	 * @param array|false $before the storage's stat() when the compose started
	 */
	private function assertUnchanged(IStorage $storage, string $internal, array|false $before): void {
		if (!self::sameFile($storage->stat($internal), $before)) {
			throw new Conflict($this->l->t('The file changed while it was being read.'));
		}
	}

	/**
	 * Size, mtime and inode: a writer in place changes the first two, a writer that replaces the file by a rename the
	 * inode. A change within the same second that keeps the size is not seen.
	 *
	 * @param array|false $a
	 * @param array|false $b
	 */
	private static function sameFile(array|false $a, array|false $b): bool {
		return is_array($a) && is_array($b) && $a['size'] === $b['size'] && $a['mtime'] === $b['mtime']
			&& ($a['ino'] ?? null) === ($b['ino'] ?? null);
	}

	/** The legacy hooks of a write to an existing file (File.php, emitPreHooks() and emitPostHooks()). */
	private function emitHooks(string $path, bool $post): bool {
		$run = true;
		$signals = $post
			? [Filesystem::signal_post_update, Filesystem::signal_post_write]
			: [Filesystem::signal_update, Filesystem::signal_write];
		foreach ($signals as $signal) {
			$args = [Filesystem::signal_param_path => $path];
			if (!$post) {
				$args[Filesystem::signal_param_run] = &$run;
			}
			\OC_Hook::emit(Filesystem::CLASSNAME, $signal, $args);
		}
		return $run;
	}

	/** Manifest's refusal, in the user's language. */
	private function manifestError(\InvalidArgumentException $e): string {
		return match ($e->getCode()) {
			Manifest::E_EMPTY => $this->l->t('The X-CFU-Compose header is empty or too long.'),
			Manifest::E_TOO_MANY => $this->l->n('The X-CFU-Compose header may list at most %n range.', 'The X-CFU-Compose header may list at most %n ranges.', Manifest::MAX_RANGES),
			Manifest::E_SYNTAX => $this->l->t('In X-CFU-Compose, each range must read %1$s or %2$s.', ['old:<first>-<last>', 'new:<first>-<last>']),
			Manifest::E_BACKWARDS => $this->l->t('In X-CFU-Compose, a range ends before it starts.'),
			Manifest::E_OLD_ORDER => $this->l->t('In X-CFU-Compose, the old ranges must be ascending and must not overlap.'),
			Manifest::E_NEW_ORDER => $this->l->t('In X-CFU-Compose, the new ranges must take the body in order, without gaps.'),
			default => $this->l->t('In X-CFU-Compose, the new ranges must cover the body exactly.'),
		};
	}

	/**
	 * X-OC-Mtime read as an upload reads it, with Nextcloud's own MtimeSanitizer: a decimal Unix time is cut to whole
	 * seconds; a time within the first day of 1970, or no number, is refused. Null when the header is not given.
	 */
	private function mtime(RequestInterface $request): ?int {
		$value = $request->getHeader('X-OC-Mtime');
		if ($value === null || $value === '') {
			return null;
		}
		try {
			return MtimeSanitizer::sanitizeMtime($value);
		} catch (\InvalidArgumentException) {
			throw new BadRequest($this->l->t('X-OC-Mtime must be a Unix time later than the first day of 1970.'));
		}
	}

	/** @return ($required is true ? int : int|null) */
	private function number(RequestInterface $request, string $header, bool $required): ?int {
		$value = $request->getHeader($header);
		if ($value === null || $value === '') {
			if ($required) {
				throw new BadRequest($this->l->t('The header %s is required.', [$header]));
			}
			return null;
		}
		if (preg_match('/^\d{1,18}\z/', $value) !== 1) {
			throw new BadRequest($this->l->t('The header %s must be a whole number of 0 or more.', [$header]));
		}
		return (int)$value;
	}
}
