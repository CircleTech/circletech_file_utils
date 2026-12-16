<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

use OC\Encryption\Util;
use OC\Files\Storage\Local;
use OC\Files\Storage\Wrapper\Jail;
use OC\Files\Storage\Wrapper\Wrapper;
use OC\Files\View;
use OC\Preview\Db\Preview;
use OC\Preview\PreviewService;
use OC\Preview\Storage\StorageFactory;
use OC\User\NoUserException;
use OCA\GroupFolders\Folder\FolderManager;
use OCA\GroupFolders\Mount\FolderStorageManager;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;

/**
 * Where Nextcloud keeps the copies of a file, and how their names are removed. Nextcloud has no public interface for
 * most of it, so this is the one class that knows its inside (read in Nextcloud 35.0.3, the
 * development version of 36 and Team Folders 23.0.3). Whatever is not as expected throws: before the deletion, nothing
 * is deleted then.
 *
 * A copy's reference (Copy::$ref) is one of
 *   ['file', file id]                          the file itself: only Nextcloud's own delete removes its name
 *   ['home', user id, path]                    a version of an own file, below <user>/files_versions
 *   ['trash', user id, name]                   a version of an own file in the trash, in <user>/files_trashbin/versions
 *   ['team', Team Folder id, "<file id>/<n>"]  a version of a Team Folder's file
 *   ['preview', file id, preview id]
 *   ['editor', path]                           a Text document's state, in the app data folder
 *   ['key', path, inode, owner, owner's inode, levels]
 *                                              a key of server-side encryption. The owner is the file or version that
 *                                              it belongs to, by its path on the disk ('' when that is not known); so
 *                                              many folders above the key are its own
 */
class CopyStore {
	/** how many folders above a key are its own: of the file's, and of one of a version in a Team Folder */
	private const OWN_KEY = 2;
	private const VERSION_KEY = 3;
	/** longer names are shortened in the trash (NC:apps/files_trashbin/lib/Trashbin.php, getTrashFilename) */
	private const TRASH_NAME_MAX = 250;
	/**
	 * From this length on (in bytes, without ".d<time>"), a name in the trash may be a shortened one, or those of its
	 * versions may be: it takes one character out for each byte too many, and a character has up to 4 bytes. The longest
	 * name, of 255 bytes, has 267 with its time, loses 18 characters and gets a "_": 267 - 72 + 1 - 12.
	 */
	private const SHORTENED_NAME_MIN = 184;

	public function __construct(
		private IRootFolder $rootFolder,
		private IConfig $config,
		private IDBConnection $db,
		private IAppManager $apps,
		private IFileAccess $fileAccess,
	) {
	}

	/** The file itself. $only: why it can only be deleted; '' when that depends on its storage. */
	public function file(File $file, string $only): Copy {
		return $this->copy(Copy::FILE, ['file', (int)$file->getId()], $file->getStorage(), $file->getInternalPath(), $only, (int)$file->getId());
	}

	/**
	 * The versions of an own file, or of one on an external storage, whose versions are in the user's home too. By
	 * name, so only while the file is at this path: later another file may be there.
	 *
	 * @return list<Copy>
	 * @throws DeleteRefused NAME_CLASH for a folder that has the name of a version: Nextcloud takes it for one when the
	 *                       file is deleted, and deletes the versions of every file in it
	 */
	public function homeVersions(DeleteRun $run): array {
		$view = new View('/' . $run->userId . '/files_versions');
		$folder = dirname($run->versionsPath);
		$folder = $folder === '.' || $folder === '/' ? '' : $folder;
		$copies = [];
		foreach (self::entries($view->is_dir($folder) ? $view->opendir($folder) : null) as $name) {
			if (!self::isVersion($name, basename($run->versionsPath))) {
				continue;
			}
			$path = ltrim($folder . '/' . $name, '/');
			if ($view->is_dir($path)) {
				if ($this->apps->isEnabledForUser('files_versions')) {
					throw new DeleteRefused(DeleteRefused::NAME_CLASH, null, $name);
				}
				continue;
			}
			[$storage, $internal] = $view->resolvePath($path);
			$copies[] = $this->copy(Copy::VERSION, ['home', $run->userId, $path], $storage, $internal, '', $storage->getCache()->getId($internal));
		}
		return $copies;
	}

	/**
	 * The versions that went to the trash with an own file: "<name>.v<version>.d<time>", time being the file's own.
	 *
	 * @return list<Copy>
	 * @throws DeleteRefused NAME_CLASH when the versions of a folder's files are there under such a name: Nextcloud
	 *                       deletes whatever starts with "<name>.v" and ends with the time
	 *                       (NC:apps/files_trashbin/lib/Trashbin.php, getVersionsFromTrash), and puts them there when a
	 *                       file goes to the trash beside a folder of that name; LONG_NAME
	 * @throws \RuntimeException when another file's version has this file's very name: Nextcloud 36 takes whatever has
	 *                           it for this file's and deletes it, too (deleteVersions); 35 only a folder
	 */
	public function trashedVersions(DeleteRun $run, TrashedFile $trashed): array {
		$view = new View('/' . $run->userId . '/files_trashbin/versions');
		$ending = '.d' . $trashed->time;
		if (strlen('/' . $trashed->name . $ending) > self::TRASH_NAME_MAX) {
			// Nextcloud 35 shortens the shortened name once more and then finds nothing to delete; 36 deletes the file and
			// leaves its versions
			throw new DeleteRefused(DeleteRefused::LONG_NAME);
		}
		$copies = [];
		foreach (self::entries($view->is_dir('') ? $view->opendir('') : null) as $name) {
			if (!str_ends_with($name, $ending)) {
				continue;
			}
			$short = substr($name, 0, -strlen($ending));
			if ($view->is_dir($name)) {
				if (($short === $trashed->name || stripos($short, $trashed->name . '.v') === 0) && $this->apps->isEnabledForUser('files_versions')) {
					throw new DeleteRefused(DeleteRefused::NAME_CLASH, null, $short);
				}
				continue;
			}
			if (!self::isVersion($short, $trashed->name)) {
				if ($short === $trashed->name && $this->apps->isEnabledForUser('files_versions')) {
					throw new \RuntimeException('a version of another file has the name of this file in the trash');
				}
				// Nextcloud cuts a piece out of the middle of a long name: this may be a version of the file
				if (strlen($trashed->name) >= self::SHORTENED_NAME_MIN) {
					throw new DeleteRefused(DeleteRefused::LONG_NAME);
				}
				continue;
			}
			[$storage, $internal] = $view->resolvePath($name);
			$copies[] = $this->copy(Copy::VERSION, ['trash', $run->userId, $name], $storage, $internal, '', $storage->getCache()->getId($internal));
		}
		return $copies;
	}

	/**
	 * The versions of a Team Folder's file, also of one in its trash: the folder named by the file's id, not the rows of
	 * the database, which go with the file while the folder stays.
	 *
	 * @return list<Copy>
	 */
	public function teamVersions(DeleteRun $run): array {
		if ($run->teamFolder === null) {
			return [];
		}
		$storage = $this->teamVersionsStorage($run->teamFolder);
		$folder = (string)($run->trashed?->formerId ?? $run->fileId);
		$copies = [];
		foreach (self::entries($storage->is_dir($folder) ? $storage->opendir($folder) : null) as $name) {
			$path = $folder . '/' . $name;
			$copies[] = $this->copy(Copy::VERSION, ['team', $run->teamFolder, $path], $storage, $path, '', $storage->getCache()->getId($path));
		}
		return $copies;
	}

	/**
	 * The previews kept for a file id, but those known already. Nextcloud stores them unencrypted.
	 *
	 * @param array<string, Copy> $known by Copy::key()
	 * @return list<Copy>
	 */
	public function previews(int $fileId, array $known): array {
		$copies = [];
		foreach (Server::get(PreviewService::class)->getAvailablePreviewsForFile($fileId) as $preview) {
			$ref = ['preview', $fileId, (string)$preview->getId()];
			if (isset($known[implode('|', $ref)])) {
				continue;
			}
			try {
				$stream = Server::get(StorageFactory::class)->readPreview($preview);
			} catch (NotFoundException) {
				// a row without a file holds nothing; Nextcloud's own job deletes it
				continue;
			}
			if (!is_resource($stream)) {
				throw new \RuntimeException('no stream for preview ' . $preview->getId());
			}
			// no interface tells a preview's place, but the opened file does
			$meta = stream_get_meta_data($stream);
			fclose($stream);
			$path = $meta['wrapper_type'] === 'plainfile' ? $meta['uri'] : null;
			$copies[] = new Copy(Copy::PREVIEW, $ref, $path, $this->appDataFolder(), $path === null ? Copy::STORAGE : '');
		}
		return $copies;
	}

	/**
	 * What the Text app keeps of a file that was open in it: a file named by the id of its own document row. Text
	 * deletes it, with the steps in its tables, when the file is deleted.
	 *
	 * @return list<Copy>
	 */
	public function editorStates(DeleteRun $run): array {
		if (!$this->db->tableExists('text_documents')) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('id')->from('text_documents')
			->where($qb->expr()->eq('context_type', $qb->createNamedParameter('file')))
			->andWhere($qb->expr()->eq('context_id', $qb->createNamedParameter($run->fileId, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$ids = $result->fetchFirstColumn();
		$result->closeCursor();
		$copies = [];
		foreach ($ids as $id) {
			$path = 'text/documents/' . $id . '.yjs';
			$node = $this->appDataFile($path);
			if ($node !== null) {
				$copies[] = $this->copy(Copy::EDITOR, ['editor', $path], $node->getStorage(), $node->getInternalPath(), '');
			}
		}
		return $copies;
	}

	/**
	 * The keys that server-side encryption keeps for the file, also one that was switched off since. The versions of an
	 * own file have none: they are read with the file's. Those of a Team Folder's file have their own, at two places, as
	 * they were copied; Nextcloud leaves both when it deletes the version, so those of versions that are gone are here,
	 * too. The second one lies with the user who made the version, and only this user's are looked for.
	 *
	 * @return list<Copy>
	 */
	public function keys(DeleteRun $run): array {
		$util = $this->encryption();
		// a Team Folder's trash is listed below a user that does not exist, which getFileKeyDir() refuses
		$folder = $run->trashed !== null && $run->teamFolder !== null
			? $util->getKeyStorageRoot() . '/files_encryption/keys/files_trashbin/groupfolders/' . $run->teamFolder . '/' . basename($run->internal)
			: $util->getFileKeyDir('', $run->path);
		// with encryption switched off, Nextcloud leaves a file's key where it was when it renames the file: the key at the
		// place of a file that is not encrypted is another one's
		$copies = $run->record->isEncrypted() ? $this->keysIn($folder, $run->file->path ?? '', $run->file->inode, self::OWN_KEY) : [];
		if ($run->teamFolder === null) {
			return $copies;
		}
		$storage = $this->teamVersionsStorage($run->teamFolder);
		$id = (string)($run->trashed?->formerId ?? $run->fileId);
		$versions = '/groupfolders/' . $run->teamFolder . '/' . $id;
		$view = new View('/');
		foreach (['/files_encryption/keys/files_versions', '/' . $run->userId . '/files_encryption/keys/files'] as $place) {
			$folder = $util->getKeyStorageRoot() . $place . $versions;
			foreach (self::entries($view->is_dir($folder) ? $view->opendir($folder) : null) as $version) {
				// the key of a user's own file at such a path would be at the second place, too
				if (is_numeric($version) && !$view->file_exists('/' . $run->userId . '/files' . $versions . '/' . $version)) {
					$disk = self::onDisk($storage, $id . '/' . $version);
					array_push($copies, ...$this->keysIn($folder . '/' . $version, $disk['path'] ?? '', $disk === null ? 0 : (int)@fileinode($disk['path']), self::VERSION_KEY));
				}
			}
		}
		return $copies;
	}

	/**
	 * @param string $folder holds a folder for each encryption module, with the keys in it
	 * @param string $owner the file or version that they belong to, by its path on the disk; '' when that is not known
	 * @param int $inode the owner's; 0 when it is not there
	 * @param int $levels OWN_KEY or VERSION_KEY
	 * @return list<Copy>
	 */
	private function keysIn(string $folder, string $owner, int $inode, int $levels): array {
		$view = new View('/');
		$copies = [];
		foreach (self::entries($view->is_dir($folder) ? $view->opendir($folder) : null) as $module) {
			$keys = rtrim($folder, '/') . '/' . $module;
			foreach (self::entries($view->is_dir($keys) ? $view->opendir($keys) : null) as $name) {
				$path = $keys . '/' . $name;
				if (!$view->is_dir($path)) {
					[$storage, $internal] = $view->resolvePath($path);
					$disk = self::onDisk($storage, $internal);
					$own = $disk === null ? 0 : (int)@fileinode($disk['path']);
					$copies[] = $this->copy(Copy::KEY, ['key', $path, $own, $owner, $inode, $levels], $storage, $internal, '');
				}
			}
		}
		return $copies;
	}

	/**
	 * Nextcloud deletes a file's keys before the file (NC:lib/private/Files/Storage/Wrapper/Encryption.php, unlink). When
	 * the file then stays, nobody can read it, wherever it has gone meanwhile.
	 *
	 * @param PendingCopy $copy a key whose only name is its hidden link
	 * @param ?int $names how many names the file has that had this key; null when it has no hidden link
	 * @return ?string where the key is missing on the disk; null when nothing needs it any more
	 * @throws \RuntimeException when the file may exist, but not where that is
	 */
	public function missingKey(PendingCopy $copy, ?int $names): ?string {
		[, $path, , $owner, $ownerInode, $levels] = $copy->ref;
		clearstatcache();
		if ($levels === self::OWN_KEY) {
			if ($names === 1) {
				return null; // deleted, or written anew, with another key
			}
			if (!$this->isThere($copy->place)) {
				if ($names === null && $this->fileAccess->getByFileId($copy->fileId) === null) {
					return null; // nothing knows of the file any more
				}
				$path = $this->keyFolder($copy) . '/' . basename(dirname((string)$path)) . '/' . basename((string)$path);
			}
		} elseif ($owner !== '' && (!file_exists((string)$owner) || fileinode((string)$owner) !== $ownerInode)) {
			return null;
		}
		$view = new View('/');
		[$storage, $internal] = $view->resolvePath((string)$path);
		$disk = self::onDisk($storage, $internal);
		if ($disk === null || $storage->file_exists($internal)) {
			return null; // it has another key by now
		}
		for ($folder = '', $parts = explode('/', dirname($internal)); $parts !== [];) {
			$folder = ltrim($folder . '/' . array_shift($parts), '/');
			if (!$storage->is_dir($folder) && $storage->mkdir($folder)) {
				$storage->getUpdater()->update($folder);
			}
		}
		return $disk['path'];
	}

	/**
	 * Where Nextcloud looks for the keys of a file that is no longer at the place it was: renamed, moved or in the trash.
	 *
	 * @throws \RuntimeException when Nextcloud does not know where the file is, or the user cannot see it there
	 */
	private function keyFolder(PendingCopy $copy): string {
		$home = $this->rootFolder->getUserFolder($copy->userId); // sets up the user's file system
		$record = $this->fileAccess->getByFileId($copy->fileId);
		$path = $record !== null && str_starts_with($record->getPath(), 'files_trashbin/') && $record->getStorageId() === $home->getMountPoint()->getNumericStorageId()
			? '/' . $copy->userId . '/' . $record->getPath()
			: $home->getFirstNodeById($copy->fileId)?->getPath();
		if ($record === null || $path === null) {
			throw new \RuntimeException('it is not known where the file is now');
		}
		return rtrim($this->encryption()->getFileKeyDir('', $path), '/');
	}

	private function encryption(): Util {
		return new Util(new View(), Server::get(IUserManager::class), Server::get(IGroupManager::class), $this->config);
	}

	/**
	 * Removes a copy's name as Nextcloud would, when it is still there.
	 *
	 * @param list<string|int> $ref
	 * @param int $inode that of the copy when it was found, 0 when not known: another file that has a version's name by
	 *                   now stays. A preview and an editor's state are named by ids that are never used again.
	 * @return bool false for a key that stays, because a file may need it
	 * @throws \Throwable when the name could not be removed
	 */
	public function removeName(array $ref, int $inode): bool {
		switch ($ref[0] ?? '') {
			case 'home':
			case 'trash':
				[$kind, $userId, $path] = $ref;
				$this->rootFolder->getUserFolder((string)$userId); // sets up the user's file system
				$view = new View('/' . $userId . ($kind === 'home' ? '/files_versions' : '/files_trashbin/versions'));
				[$storage, $internal] = $view->resolvePath((string)$path);
				$this->removeFile($storage, $internal, $inode);
				return true;
			case 'team':
				[, $folderId, $path] = $ref;
				$storage = $this->teamVersionsStorage((int)$folderId);
				$this->removeFile($storage, (string)$path, $inode);
				$this->removeEmpty($storage, dirname((string)$path), 1);
				return true;
			case 'preview':
				[, $fileId, $previewId] = $ref;
				$service = Server::get(PreviewService::class);
				/** @var Preview $preview */
				foreach ($service->getAvailablePreviewsForFile((int)$fileId) as $preview) {
					if ((string)$preview->getId() === (string)$previewId) {
						$service->deletePreview($preview);
						break;
					}
				}
				return true;
			case 'editor':
				$this->appDataFile((string)$ref[1])?->delete();
				return true;
			case 'key':
				[$storage, $internal] = (new View('/'))->resolvePath((string)$ref[1]);
				if ($this->hasFile($ref)) {
					return !$storage->file_exists($internal);
				}
				$this->removeFile($storage, $internal, $inode);
				$this->removeEmpty($storage, dirname($internal), (int)$ref[5]);
				return true;
			default:
				throw new \LogicException('no name to remove for ' . implode('|', $ref));
		}
	}

	/**
	 * Whether a file is at the place of the one that this copy belongs to, and may need it. Only a version of an own file
	 * (its file there or in the trash) and a key tell. A file's own key is needed by any file that is there, the same one
	 * or another. A version's key goes before the version does, so only another one needs it. When the place is not known,
	 * the key counts as needed.
	 *
	 * @param list<string|int> $ref
	 */
	public function hasFile(array $ref): bool {
		if ($ref[0] === 'key') {
			[, , , $owner, $ownerInode, $levels] = $ref;
			clearstatcache();
			return $owner === '' || (file_exists((string)$owner) && ($levels === self::OWN_KEY || fileinode((string)$owner) !== $ownerInode));
		}
		if ($ref[0] !== 'home' && $ref[0] !== 'trash') {
			return false;
		}
		try {
			$files = $this->rootFolder->getUserFolder((string)$ref[1]);
			$node = $ref[0] === 'home' ? $files->get((string)preg_replace('/\.v[^.]+$/D', '', (string)$ref[2]))
				: $files->getParent()->get('files_trashbin/files/' . preg_replace('/\.v[^.]+(\.d\d+)$/D', '$1', (string)$ref[2]));
		} catch (NotFoundException|NoUserException) {
			return false;
		}
		// the record of a file can outlive it
		return $node->getStorage()->file_exists($node->getInternalPath());
	}

	/** Whether only Nextcloud's record of the file is left: it names the place where the file was, and nothing is there. */
	public function isLost(FilePlace $place, ICacheEntry $record): bool {
		clearstatcache();
		return $place->onDisk !== '' && $record->getStorageId() === $place->storageId && $record->getPath() === $place->path && !file_exists($place->onDisk);
	}

	/** Whether that very file is still at its place on the disk, whatever Nextcloud's record says. */
	public function isThere(FilePlace $place): bool {
		clearstatcache();
		return $place->onDisk !== '' && file_exists($place->onDisk) && ($place->inode === 0 || fileinode($place->onDisk) === $place->inode);
	}

	/** Whether any file is at that place now, the same one or another. */
	public function isOccupied(FilePlace $place): bool {
		clearstatcache();
		return $place->onDisk !== '' ? file_exists($place->onDisk) : $this->fileAccess->getByPathInStorage($place->path, $place->storageId) !== null;
	}

	/**
	 * Whether $name is that of a version of the file. Nextcloud names them by the file's time, but takes anything
	 * numeric for one, such as ".v-1" (NC:apps/files_versions/lib/Storage.php, getVersions).
	 */
	private static function isVersion(string $name, string $file): bool {
		$version = str_starts_with($name, $file . '.v') ? substr($name, strlen($file) + 2) : '';
		return is_numeric($version) && !str_contains($version, '.');
	}

	/**
	 * Removes a folder, and so many more above it, as long as they are empty. On the disk with PHP's own call, which refuses
	 * a folder that is not empty: the storage's rmdir() deletes what another file has put there meanwhile, such as its key.
	 */
	private function removeEmpty(IStorage $storage, string $folder, int $levels): void {
		for (; $levels > 0 && $storage->is_dir($folder) && self::entries($storage->opendir($folder)) === []; $levels--, $folder = dirname($folder)) {
			$disk = self::onDisk($storage, $folder);
			if ($disk === null ? !$storage->rmdir($folder) : !@rmdir($disk['path'])) {
				return;
			}
			$storage->getUpdater()->remove($folder);
		}
	}

	private function removeFile(IStorage $storage, string $path, int $inode): void {
		clearstatcache();
		if ($storage->file_exists($path)) {
			$disk = self::onDisk($storage, $path);
			if ($inode !== 0 && $disk !== null && @fileinode($disk['path']) !== $inode) {
				return;
			}
			$storage->unlink($path);
			clearstatcache();
			if ($storage->file_exists($path)) {
				throw new \RuntimeException('a version or a key could not be deleted');
			}
		}
		if ($storage->getCache()->inCache($path)) {
			$storage->getUpdater()->remove($path);
		}
	}

	/** @param list<string|int> $ref */
	private function copy(string $kind, array $ref, IStorage $storage, string $internal, string $only, int $fileId = 0): Copy {
		$disk = self::onDisk($storage, $internal);
		if ($only === '' && $disk === null) {
			$only = Copy::STORAGE;
		}
		return new Copy($kind, $ref, $disk['path'] ?? null, $disk === null ? '' : $this->hiddenFolder($disk['root']), $only, max(0, $fileId));
	}

	/**
	 * A file's path on the server's disk, and the folder its storage starts at; null when the storage is not a folder
	 * of this server. Every jail on the way has the path below its own folder.
	 *
	 * @return array{path: string, root: string}|null
	 */
	private static function onDisk(IStorage $storage, string $path): ?array {
		while ($storage instanceof Wrapper) {
			if ($storage instanceof Jail) {
				$path = $storage->getUnjailedPath($path);
			}
			$storage = $storage->getWrapperStorage();
		}
		return $storage instanceof Local ? ['path' => $storage->getSourcePath($path), 'root' => $storage->getSourcePath('')] : null;
	}

	/**
	 * The hidden folder of a storage: at its top, beside "files", where no file view reaches; for the storage that is
	 * the whole data folder, in the app data folder.
	 */
	private function hiddenFolder(string $root): string {
		return realpath($root) === realpath($this->dataFolder()) ? $this->appDataFolder() : rtrim($root, '/') . '/' . HiddenLinks::FOLDER;
	}

	private function appDataFolder(): string {
		return $this->dataFolder() . '/' . $this->rootFolder->getAppDataDirectoryName() . '/' . HiddenLinks::FOLDER;
	}

	/** @psalm-suppress UndefinedClass \OC is defined by lib/base.php, which an analysis does not run */
	private function dataFolder(): string {
		return rtrim($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/');
	}

	private function appDataFile(string $path): ?File {
		try {
			$node = $this->rootFolder->get($this->rootFolder->getAppDataDirectoryName() . '/' . $path);
			return $node instanceof File ? $node : null;
		} catch (NotFoundException) {
			return null;
		}
	}

	/**
	 * The storage of a Team Folder's versions, without any user's access rules.
	 *
	 * @psalm-suppress UndefinedClass Team Folders is an app of its own, which may be missing
	 */
	private function teamVersionsStorage(int $folderId): IStorage {
		$folder = Server::get(FolderManager::class)->getFolder($folderId);
		if ($folder === null) {
			throw new \RuntimeException('no Team Folder ' . $folderId);
		}
		return Server::get(FolderStorageManager::class)->getBaseStorageForFolder($folderId, $folder->useSeparateStorage(), $folder, null, false, 'versions');
	}

	/**
	 * @param resource|false|null $folder
	 * @return list<string>
	 */
	private static function entries($folder): array {
		if ($folder === null) {
			return [];
		}
		if (!is_resource($folder)) {
			throw new \RuntimeException('a folder of versions cannot be read');
		}
		$names = [];
		while (($name = readdir($folder)) !== false) {
			if ($name !== '.' && $name !== '..') {
				$names[] = $name;
			}
		}
		closedir($folder);
		return $names;
	}
}
