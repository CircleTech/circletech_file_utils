<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

use OCP\App\IAppManager;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;

/**
 * The Team Folders: all of them, as the app's own admin route lists them, and their roots as the calling account sees
 * them. A folder is only ever opened through the caller's own files, so that advanced permissions and an app password's
 * limits apply (read in Team Folders 23.0.3).
 */
class GroupFoldersReader {
	private const MOUNT = 'OCA\GroupFolders\Mount\GroupMountPoint';

	/** @var array<string, array<int, IMountPoint>> the caller's Team Folder mounts by folder id, by caller */
	private array $mounts = [];

	public function __construct(
		private IAppManager $apps,
		private IRootFolder $rootFolder,
		private IMountManager $mountManager,
		private FailureLog $failures,
	) {
	}

	public function available(): bool {
		return $this->apps->isEnabledForAnyone('groupfolders');
	}

	/**
	 * @return list<array<string, mixed>>
	 * @throws Unsupported
	 */
	public function read(string $userId): array {
		$manager = OtherApp::service('OCA\GroupFolders\Folder\FolderManager');
		$items = [];
		foreach (OtherApp::array(OtherApp::call($manager, 'getAllFoldersWithSize'), 'the list of folders') as $folder) {
			$id = OtherApp::int(OtherApp::property($folder, 'id'), 'a folder\'s id');
			$groups = [];
			foreach (OtherApp::array(OtherApp::property($folder, 'groups'), 'a folder\'s groups') as $group => $details) {
				$groups[(string)$group] = OtherApp::int(is_array($details) ? $details['permissions'] ?? null : null, 'a group\'s permissions');
			}
			ksort($groups, SORT_STRING);
			$team = OtherApp::property($folder, 'teamCircleId');
			$item = [
				'id' => $id,
				'mount_point' => OtherApp::string(OtherApp::property($folder, 'mountPoint'), 'a folder\'s name'),
				// an object also when it is empty
				'groups' => (object)$groups,
				'team_circle_id' => $team === null ? null : OtherApp::string($team, 'a folder\'s Team'),
			];
			// not in Team Folders 23
			if (property_exists($folder, 'managedBy')) {
				$item['managed_by'] = $folder->managedBy;
			}
			try {
				$root = $this->root($userId, $id);
			} catch (Unsupported $e) {
				throw $e;
			} catch (\Exception $e) {
				// null never makes a client forget the id it has
				$this->failures->note('the root of Team Folder ' . $id, $e);
				$root = null;
			}
			$item['rootFileId'] = $root === null ? null : (string)$root->getId();
			$items[] = $item;
		}
		usort($items, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
		return $items;
	}

	/**
	 * The ids of the Team Folders the caller reaches, with the file id of each root. A root that fails is an exception, not
	 * left out: a client would take its tag for removed.
	 *
	 * @return array<int, int>
	 * @throws Unsupported
	 */
	public function reachable(string $userId): array {
		$out = [];
		foreach (array_keys($this->mounts($userId)) as $id) {
			$root = $this->root($userId, $id);
			if ($root !== null) {
				$out[$id] = $root->getId();
			}
		}
		return $out;
	}

	/**
	 * The root of a Team Folder in the caller's own files; null when the caller does not reach it.
	 *
	 * @throws Unsupported
	 */
	public function root(string $userId, int $folderId): ?Folder {
		$mount = $this->mounts($userId)[$folderId] ?? null;
		if ($mount === null) {
			return null;
		}
		$files = $this->rootFolder->getUserFolder($userId);
		$path = $files->getRelativePath(rtrim($mount->getMountPoint(), '/'));
		if ($path === null) {
			return null;
		}
		try {
			$node = trim($path, '/') === '' ? $files : $files->get($path);
		} catch (NotFoundException|NotPermittedException) {
			return null;
		}
		return $node instanceof Folder && $node->isReadable() && $node->getMountPoint()->getMountPoint() === $mount->getMountPoint() ? $node : null;
	}

	/** The folder a Team Folder's root lies in, for the root's WebDAV permissions. */
	public static function parentOf(Folder $root, Folder $files): Node {
		try {
			$parent = $root->getParent();
			// getParent() looks nothing up; this does, as DavUtil::getDavPermissions() will
			$parent->isCreatable();
			return $parent;
		} catch (\Exception) {
			// mounted below a folder the caller does not have
			return $files;
		}
	}

	/**
	 * @return array<int, IMountPoint>
	 * @throws Unsupported
	 */
	private function mounts(string $userId): array {
		if (isset($this->mounts[$userId])) {
			return $this->mounts[$userId];
		}
		if (!$this->available()) {
			return $this->mounts[$userId] = [];
		}
		OtherApp::needClass(self::MOUNT);
		// sets up the caller's files, and no other account's
		$path = $this->rootFolder->getUserFolder($userId)->getPath();
		$out = [];
		// findIn() leaves out a mount at the path itself: a folder that takes the place of the caller's files
		foreach ([$this->mountManager->find($path), ...$this->mountManager->findIn($path)] as $mount) {
			if ($mount !== null && is_a($mount, self::MOUNT)) {
				$out[OtherApp::int(OtherApp::call($mount, 'getFolderId'), 'a mount\'s folder id')] = $mount;
			}
		}
		return $this->mounts[$userId] = $out;
	}
}
