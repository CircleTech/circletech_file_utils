<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use OC\Files\Cache\Storage;
use OCA\CircleTechFileUtils\Db\Rule;
use OCA\CircleTechFileUtils\Db\RuleMapper;
use OCA\CircleTechFileUtils\Db\ViolationMapper;
use OCA\CircleTechFileUtils\Sandbox\SandboxTag;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;

/** The folder rules as the API answers them to an administrator, with the folders their tags are on. */
class RuleList {
	/** At most this many tagged folders are listed under a rule; the rest are counted. */
	private const FOLDERS_SHOWN = 500;
	/** The tagged ids read for a rule's list; beyond this the count says "more than". */
	private const FOLDERS_READ = 1000;
	/** The storage of a folder shared from another server (files_sharing), named so the app works without that app. */
	public const FEDERATED_SHARE_STORAGE = 'OCA\\Files_Sharing\\External\\Storage';

	public function __construct(
		private RuleMapper $rules,
		private ViolationMapper $violations,
		private AppSettings $settings,
		private ISystemTagManager $tags,
		private ISystemTagObjectMapper $tagMapper,
		private IRootFolder $rootFolder,
		private ITimeFactory $time,
		private IUserSession $userSession,
		private IUserManager $userManager,
		private IFileAccess $fileAccess,
		private IURLGenerator $urlGenerator,
		private IGroupManager $groupManager,
		private SandboxTag $sandbox,
		private FolderMarks $marks,
	) {
	}

	/**
	 * The answer of GET /api/v1/rules: the rules, each with the files and folders that carry its tag: "folders"
	 * (at most FOLDERS_SHOWN, each as describeTagged() gives it), "foldersMore" (how many more), "foldersMoreAtLeast" (true: at least that many),
	 * "tagMissing" (true: the rule's tag was deleted in Nextcloud, so the rule covers no folder),
	 * "exemptAccountDetails" (the exempt accounts as exemptDetails() gives them), "createdByName" and "updatedByName"
	 * (the display names of "createdBy" and "updatedBy"; "" when the field is null or the account was deleted, also
	 * when an account later took the same id),
	 * "reports" (how many reports the rule has within the age limit),
	 * "mark" and "markWhy" (the mark the rule gives its folders in Files, and why, as FolderMarks::forRule() gives them).
	 *
	 * @return array{rules: list<array<string, mixed>>, deletedRules: list<array{id: int, name: string, reports: int}>}
	 */
	public function all(): array {
		$files = $this->adminFiles();
		$reports = $this->violations->countByRule($this->keptSince());
		$out = [];
		$existing = [];
		foreach ($this->rules->findAll() as $rule) {
			$existing[$rule->getId()] = true;
			$data = $this->ruleData($rule);
			$data['reports'] = $reports[$rule->getId()] ?? 0;
			$data['tagName'] = $this->tagName($rule->getTagId());
			$data['sandboxTag'] = $this->sandbox->guards($rule->getTagId());
			try {
				$ids = $this->tagMapper->getObjectIdsForTags((string)$rule->getTagId(), 'files', self::FOLDERS_READ + 1);
				$data['tagMissing'] = false;
			} catch (TagNotFoundException) {
				$ids = [];
				$data['tagMissing'] = true;
			}
			$data['folders'] = array_map(fn ($id): array => $this->describeTagged((int)$id, $files), array_slice($ids, 0, self::FOLDERS_SHOWN));
			$data['foldersMore'] = max(0, min(count($ids), self::FOLDERS_READ) - self::FOLDERS_SHOWN);
			$data['foldersMoreAtLeast'] = count($ids) > self::FOLDERS_READ;
			$data['exemptAccountDetails'] = $this->exemptDetails($rule->exemptAccountList());
			try {
				$mark = FolderMarks::forRule($rule->isEnabled(), $rule->isEnforced(), $rule->typeList(), $this->marks->tagRestricted($rule->getTagId()));
			} catch (\InvalidArgumentException) {
				// a stored list the filter cannot read either: the rule judges nothing, so no mark
				$mark = ['mark' => null, 'why' => null];
			}
			$data['mark'] = $mark['mark'];
			$data['markWhy'] = $mark['why'];
			$out[] = $data;
		}
		// rules deleted since, whose reports are kept: the list of reports can be filtered by them too
		$deletedRules = [];
		foreach ($reports as $ruleId => $count) {
			if (!isset($existing[$ruleId])) {
				$deletedRules[] = ['id' => $ruleId, 'name' => $this->violations->newestRuleName($ruleId) ?? '', 'reports' => $count];
			}
		}
		return ['rules' => $out, 'deletedRules' => $deletedRules];
	}

	/**
	 * A rule as the API answers it: its settings, and the display names of who created it and who changed it last ("" for
	 * an account that was deleted, even when another account took its id since).
	 *
	 * @return array<string, mixed>
	 */
	public function ruleData(Rule $rule): array {
		$data = $rule->jsonSerialize();
		$data['createdByName'] = $rule->isCreatedByGone() ? '' : $this->displayName($rule->getCreatedBy());
		$data['updatedByName'] = $rule->isUpdatedByGone() ? '' : $this->displayName($rule->getUpdatedBy());
		return $data;
	}

	public function tagName(int $tagId): string {
		try {
			$tag = $this->tags->getTagsByIds([(string)$tagId])[(string)$tagId] ?? null;
			return $tag?->getName() ?? '';
		} catch (TagNotFoundException) {
			return '';
		}
	}

	/**
	 * The start of the reports the page shows, counts and deletes: those within the age limit, which the daily job
	 * keeps (0: every report).
	 */
	public function keptSince(): int {
		return $this->settings->reportsKeptSince($this->time->getTime());
	}

	/** The Files of the administrator who uses the page. */
	public function adminFiles(): ?Folder {
		$uid = $this->userSession->getUser()?->getUID();
		if ($uid === null) {
			return null;
		}
		try {
			return $this->rootFolder->getUserFolder($uid);
		} catch (\Exception) {
			return null;
		}
	}

	/**
	 * The node with this file id inside the administrator's Files, or null. Root::getFirstNodeByIdInPath accepts a
	 * cached path that only starts with "/<uid>/files", which "files_trashbin" and "files_versions" do as well
	 * (NC:lib/private/Files/Node/Root.php:372-373), so the relative path decides.
	 */
	public function nodeInFiles(Folder $files, int $fileId): ?Node {
		$node = $files->getFirstNodeById($fileId);
		return $node !== null && $files->getRelativePath($node->getPath()) !== null ? $node : null;
	}

	/**
	 * A file or folder that carries a rule's tag, as the page shows it. "place" says where it is:
	 * - "files": in the administrator's Files, at "path", opened by "link";
	 * - "remote": shared from another server, which stores it: the rule judges only what is written to it through
	 *   this server's WebDAV, uploads by name only; "path" and "link" as for "files" when it is in the
	 *   administrator's Files, empty otherwise;
	 * - "home": in the Files of the user "owner" ("ownerName" is the user's display name), at "path" there;
	 * - "trash": in the trash of the user "owner", "path" is its name there;
	 * - "elsewhere": it exists, but neither in the administrator's Files nor in a user's own files (for example in a
	 *   Team Folder of a group the administrator is not in);
	 * - "gone": it no longer exists.
	 * Another user's folder is found through the file cache alone: nothing of that user is set up for this request.
	 *
	 * @return array{fileId: int, place: string, isFolder: bool, path: string, link: string, owner: string, ownerName: string}
	 */
	public function describeTagged(int $fileId, ?Folder $files): array {
		$out = ['fileId' => $fileId, 'place' => 'gone', 'isFolder' => true, 'path' => '', 'link' => '', 'owner' => '', 'ownerName' => ''];
		$node = $files === null ? null : $this->nodeInFiles($files, $fileId);
		if ($node !== null) {
			// shared from another server: the storage wrapper skips it (FileSystemSetupListener), the WebDAV plugin does not
			$out['place'] = $node->getStorage()->instanceOfStorage(self::FEDERATED_SHARE_STORAGE) ? 'remote' : 'files';
			$out['isFolder'] = $node instanceof Folder;
			$out['path'] = $files->getRelativePath($node->getPath()) ?? $node->getName();
			$out['link'] = $this->urlGenerator->linkToRoute('files.View.showFile', ['fileid' => $fileId]);
			return $out;
		}
		$entry = $this->fileAccess->getByFileId($fileId);
		if ($entry === null) {
			return $out;
		}
		$out['isFolder'] = $entry->getMimeType() === FileInfo::MIMETYPE_FOLDER;
		$storageId = Storage::getStorageId($entry->getStorageId()) ?? '';
		// a share from another server keeps its own file cache, under "shared::<hash>" (files_sharing External\Storage)
		$out['place'] = str_starts_with($storageId, 'shared::') ? 'remote' : 'elsewhere';
		$owner = $out['place'] === 'elsewhere' ? self::homeOwner($storageId) : null;
		$path = $entry->getPath();
		if ($owner === null) {
			return $out;
		}
		if ($path === 'files' || str_starts_with($path, 'files/')) {
			$out['place'] = 'home';
			$out['path'] = substr($path, strlen('files')) ?: '/';
		} elseif (str_starts_with($path, 'files_trashbin/files/')) {
			// the trash keeps "Name.d<deletion time>" for the top item of each deletion
			$out['place'] = 'trash';
			$out['path'] = (string)preg_replace('/^([^\/]*)\.d\d+/', '$1', substr($path, strlen('files_trashbin/files/')));
		} else {
			return $out;
		}
		$out['owner'] = $owner;
		$out['ownerName'] = $this->userManager->getDisplayName($owner) ?? $owner;
		return $out;
	}

	/**
	 * The exempt accounts for the page: "name" is the display name, empty when the account no longer exists;
	 * "administrator" is false when the exemption no longer applies (the account lost its rights or is gone).
	 *
	 * @param list<string> $ids
	 * @return list<array{id: string, name: string, administrator: bool}>
	 */
	private function exemptDetails(array $ids): array {
		return array_map(function (string $id): array {
			$user = $this->userManager->get($id);
			return ['id' => $id, 'name' => $user?->getDisplayName() ?? '', 'administrator' => $user !== null && $this->groupManager->isAdmin($id)];
		}, $ids);
	}

	/** The display name of an account, for the page; "" when there is no id or the account no longer exists. */
	private function displayName(?string $uid): string {
		return $uid === null || $uid === '' ? '' : ($this->userManager->getDisplayName($uid) ?? '');
	}

	/** The user whose own storage this is ("home::alice", or "object::user:alice" on object storage); null otherwise. */
	private static function homeOwner(string $storageId): ?string {
		foreach (['home::', 'object::user:'] as $prefix) {
			if (str_starts_with($storageId, $prefix)) {
				return substr($storageId, strlen($prefix));
			}
		}
		return null;
	}
}
