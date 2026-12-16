<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Sandbox;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Db\Rule;
use OCA\CircleTechFileUtils\Db\RuleMapper;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\Exceptions\AppConfigUnknownKeyException;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\FileInfo;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\Share\IShare;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;

/**
 * Kraken's Sandbox tag: a restricted system tag on the root of a Group folder that Kraken keeps for training (a
 * Sandbox), whose contents can be deleted for good at any time. Kraken gives its id (PUT /api/v1/sandbox) at each sync; a tag's name never makes a tag the Sandbox tag.
 *
 * Kraken honours the tag only while it is restricted (visible to users, assignable by administrators only) and no
 * group may assign it, and so does this app. What is read here lasts one request: Nextcloud dispatches no event when
 * a tag's groups change (NC:lib/private/SystemTag/SystemTagManager.php:437-467).
 */
class SandboxTag {
	public const KEY = 'sandbox_tag_id';
	/** Nextcloud 35 counts its tags from 1; 36 gives a new tag a long id, such as 163788706120347648 (Snowflake). */
	public const ID_MAX = PHP_INT_MAX;

	/** Nothing stored. */
	public const NONE = 'none';
	/** Stored, but not a whole number from 1 to ID_MAX. */
	public const INVALID = 'invalid';
	/** No tag has the stored id. */
	public const MISSING = 'missing';
	/** The tag is not restricted: users may assign it, or do not see it. */
	public const NOT_RESTRICTED = 'not_restricted';
	/** Groups may assign the tag. */
	public const GROUPS = 'groups';
	/** The Sandbox tag, as Kraken honours it. */
	public const HONOURED = 'honoured';

	/** Where a file or folder is: the root of a Sandbox, or below one. */
	public const ROOT = 'root';
	public const INSIDE = 'inside';

	/** At most this many folders carrying the tag are read: Kraken puts it on one Group folder per Team. */
	public const ROOTS_READ = 1000;
	/** The mount type of a Group folder (groupfolders' GroupMountPoint::getMountType). */
	private const GROUP_MOUNT = 'group';

	/** @var array{state: string, tagId: ?int, tagName: ?string, stored: ?string}|null */
	private ?array $state = null;
	/** @var list<int>|null the folders carrying the honoured tag */
	private ?array $roots = null;
	/** @var array<int, array{int, string}>|null each tagged folder's storage and path, by its id (none for one not in the cache) */
	private ?array $rootEntries = null;
	/** @var array<string, int|null> the Sandbox root a mount is in, by the mount's place */
	private array $mounts = [];

	public function __construct(
		private IAppConfig $config,
		private ISystemTagManager $tags,
		private ISystemTagObjectMapper $tagMapper,
		private RuleMapper $rules,
		private IFileAccess $fileAccess,
	) {
	}

	/**
	 * The stored tag and its state; "stored" is the stored text when it is not valid or no tag has the id (the page shows
	 * it: JavaScript rounds an id as long as Nextcloud 36's). Reads no folder rule: the marks
	 * do not depend on them (storedRule() does).
	 *
	 * @return array{state: string, tagId: ?int, tagName: ?string, stored: ?string}
	 */
	public function state(): array {
		if ($this->state !== null) {
			return $this->state;
		}
		$stored = $this->stored();
		$state = ['state' => self::NONE, 'tagId' => null, 'tagName' => null, 'stored' => null];
		if ($stored === null) {
			return $this->state = $state;
		}
		$id = self::validId($stored);
		if ($id === null) {
			$state['state'] = self::INVALID;
			$state['stored'] = $stored;
			return $this->state = $state;
		}
		$state['tagId'] = $id;
		$tag = $this->tag($id);
		if ($tag === null) {
			$state['state'] = self::MISSING;
			$state['stored'] = (string)$id;
			return $this->state = $state;
		}
		$state['tagName'] = $tag->getName();
		if (!$tag->isUserVisible() || $tag->isUserAssignable()) {
			$state['state'] = self::NOT_RESTRICTED;
		} elseif ($this->tags->getTagGroups($tag) !== []) {
			$state['state'] = self::GROUPS;
		} else {
			$state['state'] = self::HONOURED;
		}
		return $this->state = $state;
	}

	/** The API's view: what Kraken and the settings page read. @return array<string, mixed> */
	public function toArray(): array {
		$s = $this->state();
		$rule = $this->storedRule();
		return [
			'tagId' => $s['tagId'],
			'tagName' => $s['tagName'],
			'valid' => $s['state'] !== self::NONE && $s['state'] !== self::INVALID,
			'honoured' => $s['state'] === self::HONOURED,
			// null when honoured; otherwise none, invalid, missing, not_restricted or groups
			'reason' => $s['state'] === self::HONOURED ? null : $s['state'],
			'stored' => $s['stored'],
			'ruleId' => $rule?->getId(),
			'ruleName' => $rule?->getName(),
		];
	}

	/** The id of the Sandbox tag while it is honoured; null otherwise. */
	public function honouredId(): ?int {
		$s = $this->state();
		return $s['state'] === self::HONOURED ? $s['tagId'] : null;
	}

	/**
	 * Whether a folder rule must not take this tag: it is the stored Sandbox tag, honoured or not (a tag no longer
	 * honoured can be honoured again).
	 */
	public function guards(int $tagId): bool {
		return $this->state()['tagId'] === $tagId;
	}

	/**
	 * Whether a tag of this name is the stored Sandbox tag. Nextcloud compares tag names without regard to case
	 * (NC:lib/private/SystemTag/SystemTagManager.php:179-185), so a new rule named so is refused as by the tag's id.
	 */
	public function guardsName(string $name): bool {
		$tagName = $this->state()['tagName'];
		return $tagName !== null && mb_strtolower($tagName) === mb_strtolower($name);
	}

	/** A folder rule on the stored tag, which should not exist (no rule may take the stored tag); null when none. */
	public function storedRule(): ?Rule {
		$id = $this->state()['tagId'];
		return $id === null ? null : $this->ruleOn($id);
	}

	public function tagExists(int $id): bool {
		return $this->tag($id) !== null;
	}

	/** A folder rule bound to this tag, switched on or off; null when there is none. */
	public function ruleOn(int $tagId): ?Rule {
		foreach ($this->rules->findAll() as $rule) {
			if ($rule->getTagId() === $tagId) {
				return $rule;
			}
		}
		return null;
	}

	public function set(int $id): void {
		try {
			$this->config->setValueInt(Application::APP_ID, self::KEY, $id);
		} catch (AppConfigTypeConflictException) {
			// stored with another type (occ's --type=string while the app was disabled, for one), which setValueInt()
			// refuses to change (NC:lib/private/AppConfig.php:537-550): the id given replaces it as an integer
			$this->config->deleteKey(Application::APP_ID, self::KEY);
			$this->config->setValueInt(Application::APP_ID, self::KEY, $id);
		}
		$this->forget();
	}

	public function delete(): void {
		$this->config->deleteKey(Application::APP_ID, self::KEY);
		$this->forget();
	}

	/** Forgets what was read: after a change, and in a background job, which runs for long in one process. */
	public function forget(): void {
		$this->config->clearCache();
		$this->state = null;
		$this->roots = null;
		$this->rootEntries = null;
		$this->mounts = [];
	}

	/** The id in a stored text: digits only, from 1 to ID_MAX; null for anything else (a sign, a space, a line break). */
	public static function validId(string $stored): ?int {
		// D: "$" at the very end, not before a final line break
		if (preg_match('/^[0-9]+$/D', $stored) !== 1) {
			return null;
		}
		$digits = ltrim($stored, '0');
		// compared as text: a larger number would become the maximum in the cast
		$max = (string)self::ID_MAX;
		if ($digits === '' || strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
			return null;
		}
		return (int)$digits;
	}

	/**
	 * Where a file or folder is: ROOT for a Sandbox's root, INSIDE below one, null in no Sandbox or while no tag is
	 * honoured. A Sandbox's root is the root of a Group folder that carries the honoured tag; the tag on any other
	 * folder makes nothing, as for Kraken, which puts it only on Group folders.
	 */
	public function placeOf(FileInfo $info): ?string {
		$root = $this->rootOfMount($info->getMountPoint(), true);
		if ($root === null) {
			return null;
		}
		return $info->getId() === $root ? self::ROOT : self::INSIDE;
	}

	/** The Sandbox root a mount is in; null for none. A share received follows the share to its source, once. */
	private function rootOfMount(IMountPoint $mount, bool $followShare): ?int {
		if ($this->honouredId() === null) {
			return null;
		}
		$key = $mount->getMountPoint();
		if (array_key_exists($key, $this->mounts)) {
			return $this->mounts[$key];
		}
		$root = null;
		if ($mount->getMountType() === self::GROUP_MOUNT) {
			$id = $mount->getStorageRootId();
			$root = in_array($id, $this->roots(), true) ? $id : null;
		} elseif ($followShare && method_exists($mount, 'getShare')) {
			// a share received (files_sharing's SharedMount), named by its method: the app works without files_sharing
			$share = $mount->getShare();
			$root = $share instanceof IShare ? $this->rootOfShare($share) : null;
		}
		return $this->mounts[$key] = $root;
	}

	/**
	 * The Sandbox root a share's source is in. First by the file cache alone (same storage, a tagged folder or below it),
	 * so that no share's owner gets their files set up for a share outside every Sandbox; then by the source's own
	 * mount, which must be a Group folder's.
	 */
	private function rootOfShare(IShare $share): ?int {
		$entry = $this->fileAccess->getByFileId($share->getNodeId());
		if ($entry === null) {
			return null;
		}
		$within = false;
		$path = $entry->getPath();
		foreach ($this->rootEntries() as [$storageId, $rootPath]) {
			// a Group folder's root can be shared too (groupfolders' allow_root_share, on unless switched off)
			if ($storageId === $entry->getStorageId()
				&& ($rootPath === '' || $path === $rootPath || str_starts_with($path, $rootPath . '/'))) {
				$within = true;
				break;
			}
		}
		if (!$within) {
			return null;
		}
		try {
			$node = $share->getNode();
		} catch (NotFoundException) {
			return null;
		}
		return $this->rootOfMount($node->getMountPoint(), false);
	}

	/** Whether the honoured tag is on ROOTS_READ files and folders or more, so that some Sandboxes may go unmarked. */
	public function rootsCut(): bool {
		return count($this->roots()) >= self::ROOTS_READ;
	}

	/** @return list<int> */
	private function roots(): array {
		if ($this->roots === null) {
			$tagId = $this->honouredId();
			try {
				$ids = $tagId === null ? [] : $this->tagMapper->getObjectIdsForTags((string)$tagId, 'files', self::ROOTS_READ);
			} catch (TagNotFoundException) {
				$ids = [];
			}
			$this->roots = array_values(array_map('intval', $ids));
		}
		return $this->roots;
	}

	/** @return array<int, array{int, string}> the tagged folders' storages and paths, read in one query */
	private function rootEntries(): array {
		if ($this->rootEntries === null) {
			$this->rootEntries = [];
			// at most ROOTS_READ ids, within the 1000 of an IN list on Oracle; none: no query
			foreach ($this->roots() === [] ? [] : $this->fileAccess->getByFileIds($this->roots()) as $id => $entry) {
				$this->rootEntries[$id] = [$entry->getStorageId(), $entry->getPath()];
			}
		}
		return $this->rootEntries;
	}

	private function tag(int $id): ?ISystemTag {
		try {
			return $this->tags->getTagsByIds([(string)$id])[(string)$id] ?? null;
		} catch (TagNotFoundException) {
			return null;
		}
	}

	/** The stored text; null when nothing is stored. */
	private function stored(): ?string {
		try {
			return (string)$this->config->getDetails(Application::APP_ID, self::KEY)['value'];
		} catch (AppConfigUnknownKeyException) {
			return null;
		}
	}
}
