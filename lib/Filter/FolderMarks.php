<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use OC\Files\Storage\Wrapper\Wrapper;
use OCA\CircleTechFileUtils\Check\TypeList;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\FileInfo;
use OCP\Files\IHomeStorage;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use OCP\Share\IShare;
use OCP\SystemTag\ISystemTagManager;

/**
 * The marks of folder rules on folder icons in Files (FolderMarkPlugin, js/files.js):
 * - CONTAINERS, the CryptoCult mark: a switched-on rule refuses files written into the folder and accepts only
 *   CryptoCult containers in its strict form (TypeList::strictGap()), and the filter refuses an overwrite there too
 *   (refusesOverwrites());
 * - TYPES, the filter: a switched-on rule refuses some files written into the folder.
 *
 * Rules that only report, switched-off rules and rules whose tag users may assign mark nothing. A mark says what the
 * filter refuses from now on, never what the folder holds.
 */
class FolderMarks {
	public const CONTAINERS = 'containers';
	public const TYPES = 'types';

	/** Why a rule marks no folder (forRule); why the filter for a rule that accepts only containers is a TypeList::GAP_*. */
	public const WHY_OFF = 'off';
	public const WHY_REPORT = 'report';
	public const WHY_TAG = 'tag';

	/** @var array<int, bool> tag id => restricted, for this request */
	private array $restricted = [];
	private ?bool $anyMark = null;
	/** @var array<int, true>|null the storages (numeric ids) that hold a folder carrying a rule's tag, for this request */
	private ?array $taggedStorages = null;
	/** @var array<string, array{mark: ?string, rules: list<ActiveRule>}> covering() by folder, for this request */
	private array $covering = [];
	/** @var array<int, array{name: string, list: string, containers: bool, types: list<string>}> rulesOf() by rule id */
	private array $described = [];

	public function __construct(
		private RuleRepository $rules,
		private Gate $gate,
		private AppSettings $settings,
		private ISystemTagManager $tags,
		private IFileAccess $fileAccess,
		private IL10N $l,
	) {
	}

	/**
	 * The mark a rule gives the folders it covers, and why: why none, or why the filter although the rule accepts only
	 * containers. A folder whose storage does not refuse overwrites gets the filter whatever a rule gives.
	 *
	 * @return array{mark: ?string, why: ?string}
	 */
	public static function forRule(bool $enabled, bool $enforced, TypeList $types, bool $tagRestricted): array {
		if (!$enabled) {
			return ['mark' => null, 'why' => self::WHY_OFF];
		}
		if (!$enforced) {
			return ['mark' => null, 'why' => self::WHY_REPORT];
		}
		if (!$tagRestricted) {
			return ['mark' => null, 'why' => self::WHY_TAG];
		}
		if (!$types->containersOnly()) {
			return ['mark' => self::TYPES, 'why' => null];
		}
		$gap = $types->strictGap();
		return $gap === null ? ['mark' => self::CONTAINERS, 'why' => null] : ['mark' => self::TYPES, 'why' => $gap];
	}

	/** Whether a switched-on rule that refuses files has its tag on a folder: otherwise no folder carries a mark. */
	public function anyMark(): bool {
		if ($this->anyMark !== null) {
			return $this->anyMark;
		}
		if (!$this->settings->isEnabled(AppSettings::FEATURE_FILTER)) {
			return $this->anyMark = false;
		}
		foreach ($this->rules->taggedFolders() as $ruleIds) {
			foreach ($ruleIds as $id) {
				if ($this->rules->rule($id)?->enforced === true) {
					return $this->anyMark = true;
				}
			}
		}
		return $this->anyMark = false;
	}

	/** A folder's mark as the account of this request sees it: CONTAINERS, TYPES or null (null for a file too). */
	public function markOf(FileInfo $info): ?string {
		return $this->covering($info)['mark'];
	}

	/**
	 * The rules that give a folder its mark, for the box Files shows on it: each with its name and what it accepts or
	 * refuses, the type names in the language of the account; [] for a folder without a mark and for a file. Rules that
	 * only report or are switched off are not named, as they mark nothing. "containers" only for a rule in the strict
	 * form that earns the CryptoCult mark; another containers-only rule lists its types, as any rule.
	 *
	 * @return list<array{name: string, list: string, containers: bool, types: list<string>}>
	 */
	public function rulesOf(FileInfo $info): array {
		$out = [];
		foreach ($this->covering($info)['rules'] as $rule) {
			$out[] = $this->described[$rule->id] ??= $this->describe($rule);
		}
		return $out;
	}

	/** @return array{name: string, list: string, containers: bool, types: list<string>} */
	private function describe(ActiveRule $rule): array {
		$strict = $rule->types->containersOnly() && $rule->types->strictGap() === null;
		$types = [];
		if (!$strict) {
			$types = array_map(fn (string $kind): string => KindLabels::label($this->l, $kind), $rule->types->kinds);
			foreach ($rule->types->extensions as $extension) {
				$types[] = '.' . $extension;
			}
		}
		return ['name' => $rule->name, 'list' => $rule->types->list, 'containers' => $strict, 'types' => $types];
	}

	/**
	 * A folder's mark and the switched-on refusing rules over it whose tag is restricted, read once per folder and
	 * request (the two properties ask both).
	 *
	 * @return array{mark: ?string, rules: list<ActiveRule>}
	 */
	private function covering(FileInfo $info): array {
		$key = $info->getId() . "\n" . $info->getPath();
		return $this->covering[$key] ??= $this->readCovering($info);
	}

	/** @return array{mark: ?string, rules: list<ActiveRule>} */
	private function readCovering(FileInfo $info): array {
		$none = ['mark' => null, 'rules' => []];
		if ($info->getType() !== FileInfo::TYPE_FOLDER || !$this->anyMark()) {
			return $none;
		}
		$storage = $info->getStorage();
		$path = trim($info->getInternalPath(), '/');
		// Nextcloud's REPORT by tag gives nodes whose internal path lacks the home storage's "files/" (seen in 35.0.3): a
		// path that does not agree with the node's own is read from the file cache by the node's id
		$mountPoint = rtrim($info->getMountPoint()->getMountPoint(), '/');
		if (rtrim($mountPoint . '/' . $path, '/') !== rtrim($info->getPath(), '/')) {
			$cached = $storage->getCache()->getPathById((int)$info->getId());
			if ($cached === null) {
				return $none;
			}
			$path = trim($cached, '/');
		}
		// a home storage's versions, trash and uploads are not the user's files: the filter judges none of them
		if ($storage->instanceOfStorage(IHomeStorage::class) && $path !== 'files' && !str_starts_with($path, 'files/')) {
			return $none;
		}
		// a share received: first from the file cache whether a rule's tag can be over its source at all, so that a
		// listing does not set up every share in it (Nextcloud sets them up lazily,
		// NC:apps/files_sharing/lib/SharedStorage.php:125-131); FilterPlugin::ruleStorage() would
		$mount = $info->getMountPoint();
		if ($storage->instanceOfStorage(ISharedStorage::class) && method_exists($mount, 'getShare')) {
			$share = $mount->getShare();
			if (!$share instanceof IShare || !$this->mayBeCovered($share)) {
				return $none;
			}
		}
		[$ruleStorage, $rulePath] = FilterPlugin::ruleStorage($storage, $path);
		$mark = null;
		$rules = [];
		foreach ($this->gate->refusingRulesInto($ruleStorage, $rulePath, (int)$info->getId()) as $rule) {
			$ruleMark = self::forRule(true, true, $rule->types, $this->tagRestricted($rule->tagId))['mark'];
			if ($ruleMark === null) {
				continue;
			}
			$rules[] = $rule;
			// the more particular mark wins: a strict containers-only rule over any other
			if ($ruleMark === self::CONTAINERS || $mark === null) {
				$mark = $ruleMark;
			}
		}
		if ($mark === self::CONTAINERS && !self::refusesOverwrites($ruleStorage, $rulePath)) {
			$mark = self::TYPES;
		}
		usort($rules, static fn (ActiveRule $a, ActiveRule $b): int => strnatcasecmp($a->name, $b->name));
		return ['mark' => $mark, 'rules' => $rules];
	}

	/**
	 * Whether the tag is restricted now: users see it, only administrators assign it, and no group may. A rule's tag is
	 * checked so only when the rule is created; one an administrator opened up since makes no mark.
	 */
	public function tagRestricted(int $tagId): bool {
		if (!array_key_exists($tagId, $this->restricted)) {
			try {
				$tag = $tagId > 0 ? $this->tags->getTagsByIds([(string)$tagId])[(string)$tagId] ?? null : null;
				$this->restricted[$tagId] = $tag !== null && $tag->isUserVisible() && !$tag->isUserAssignable()
					&& $this->tags->getTagGroups($tag) === [];
			} catch (\Throwable) {
				// no such tag, or one that cannot be read: no mark
				$this->restricted[$tagId] = false;
			}
		}
		return $this->restricted[$tagId];
	}

	/**
	 * Whether the filter refuses an overwrite in the folder, not only reports it: its own wrapper is asked, as it decides
	 * for a write (FilterWrapper::usesPartFiles()). None judges a folder from another server; object storage takes no
	 * part file. The wrapper sits below a share's permissions (NC:apps/files_sharing/lib/SharedStorage.php:181-184), so
	 * a recipient who may only edit is refused all the same, and above a Team Folder's advanced permissions, so someone
	 * they let edit but not create there has an overwrite judged after it is written.
	 */
	private static function refusesOverwrites(IStorage $ruleStorage, string $rulePath): bool {
		$storage = $ruleStorage;
		while (!$storage instanceof FilterWrapper && $storage instanceof Wrapper) {
			$storage = $storage->getWrapperStorage();
		}
		return $storage instanceof FilterWrapper && $storage->takesPartFilesIn($rulePath);
	}

	/** Whether a folder carrying a rule's tag lies on the storage of the share's source, by the file cache alone. */
	private function mayBeCovered(IShare $share): bool {
		if ($this->taggedStorages === null) {
			$this->taggedStorages = [];
			// at most 1000 ids in one IN list (Oracle)
			foreach (array_chunk(array_keys($this->rules->taggedFolders()), 1000) as $ids) {
				foreach ($this->fileAccess->getByFileIds($ids) as $entry) {
					$this->taggedStorages[$entry->getStorageId()] = true;
				}
			}
		}
		$entry = $share->getNodeCacheEntry() ?? $this->fileAccess->getByFileId($share->getNodeId());
		return $entry !== null && isset($this->taggedStorages[$entry->getStorageId()]);
	}
}
