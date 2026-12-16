<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\GroupFolders\Trash\TrashManager as TeamTrashManager;
use OCP\App\IAppManager;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IUser;
use OCP\Server;

/**
 * Files in the trash, of the user's own files and of Team Folders (read in Nextcloud 35.0.3, the development version of
 * 36 and Team Folders 23.0.3).
 * The trash app may be disabled, so its classes are asked for only here and only when it is enabled.
 */
class TrashItems {
	/** by its name only: the app may be missing */
	private const TEAM_ITEM = 'OCA\GroupFolders\Trash\GroupTrashItem';
	/**
	 * The trash of the user's own files, by its names in Nextcloud 35 and 36. 35 deletes a file's versions before the file,
	 * 36 after it: either way, all of them have their hidden links by then.
	 */
	private const OWN_TRASH = ['OCA\Files_Trashbin\Trash\LegacyTrashBackend', 'OCA\Files_Trashbin\Trash\TrashBackend'];

	public function __construct(
		private IAppManager $apps,
		private IConfig $config,
		private IRootFolder $rootFolder,
		private IFileAccess $fileAccess,
	) {
	}

	/**
	 * The file with this id that the user sees in the trash, but not one inside a deleted folder.
	 *
	 * @throws DeleteRefused
	 */
	public function find(IUser $user, int $fileId): TrashedFile {
		if (!$this->apps->isEnabledForUser('files_trashbin', $user)) {
			throw new DeleteRefused(DeleteRefused::NOT_FOUND);
		}
		// the administrator's setting that nobody deletes from the trash by hand (NC:apps/files_trashbin/lib/Service/ConfigService.php)
		if (!$this->config->getSystemValueBool('files.trash.delete', true)) {
			throw new DeleteRefused(DeleteRefused::NOT_DELETABLE);
		}
		foreach (Server::get(ITrashManager::class)->listTrashRoot($user) as $item) {
			if ((int)$item->getId() === $fileId) {
				return $this->describe($user, $item, $fileId);
			}
		}
		throw new DeleteRefused(DeleteRefused::NOT_FOUND);
	}

	private function describe(IUser $user, ITrashItem $item, int $fileId): TrashedFile {
		$teamFolder = null;
		if ($item::class === self::TEAM_ITEM && method_exists($item, 'getTrashNode')) {
			// "/<id of the Team Folder>/<name>"
			$teamFolder = (int)explode('/', $item->getTrashPath())[1];
			$node = $item->getTrashNode();
		} elseif (in_array($item->getTrashBackend()::class, self::OWN_TRASH, true)) {
			try {
				$node = $this->rootFolder->getUserFolder($user->getUID())->getParent()->get('files_trashbin/files/' . ltrim($item->getTrashPath(), '/'));
			} catch (NotFoundException) {
				throw new DeleteRefused(DeleteRefused::NOT_FOUND);
			}
		} else {
			throw new DeleteRefused(DeleteRefused::UNSUPPORTED);
		}
		if (!$node instanceof File) {
			throw new DeleteRefused(DeleteRefused::FOLDER);
		}
		$ending = '.d' . $item->getDeletedTime();
		if ($node->getId() !== $fileId || !str_ends_with($node->getInternalPath(), $ending)) {
			throw new DeleteRefused(DeleteRefused::CHANGED);
		}
		$name = substr(basename($node->getInternalPath()), 0, -strlen($ending));
		return new TrashedFile($node, $name, $item->getDeletedTime(), $teamFolder,
			$teamFolder === null ? null : $this->formerId($teamFolder, $name, $item->getDeletedTime(), $fileId), ltrim($item->getOriginalLocation(), '/'),
			static function () use ($item): void {
				Server::get(ITrashManager::class)->removeItem($item);
			});
	}

	/**
	 * The id that Team Folders noted when the file went to the trash, when it is another one than now.
	 *
	 * @psalm-suppress UndefinedClass Team Folders is an app of its own, which may be missing
	 */
	private function formerId(int $teamFolder, string $name, int $time, int $fileId): ?int {
		foreach (Server::get(TeamTrashManager::class)->listTrashItemForFolders([$teamFolder], $name) as $row) {
			$id = (int)$row['file_id'];
			if ((int)$row['deleted_time'] === $time && $id > 0 && $id !== $fileId) {
				// as long as a file has this id, the versions are that file's
				return $this->fileAccess->getByFileId($id) === null ? $id : null;
			}
		}
		return null;
	}
}
