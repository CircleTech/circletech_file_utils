<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

use OCA\CircleTechFileUtils\Sandbox\SandboxTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;

/** The stored Sandbox tag, the tag the client names, and the Team Folders whose root carries it. */
class SandboxReader {
	public function __construct(
		private SandboxTag $sandbox,
		private ISystemTagManager $tags,
		private ISystemTagObjectMapper $tagMapper,
		private GroupFoldersReader $folders,
	) {
	}

	/**
	 * @return array{stored: array<string, mixed>, tag: ?array<string, mixed>, carriers: list<string>}
	 * @throws Unsupported
	 */
	public function read(string $userId, ?int $tagId): array {
		$tag = $tagId === null ? null : $this->tag($tagId);
		return [
			'stored' => $this->sandbox->toArray(),
			'tag' => $tag,
			'carriers' => $tag !== null && $tag['exists'] ? $this->carriers($userId, (string)$tagId) : [],
		];
	}

	/** @return array<string, mixed> */
	private function tag(int $id): array {
		try {
			$tag = $this->tags->getTagsByIds([(string)$id])[(string)$id] ?? null;
		} catch (TagNotFoundException) {
			$tag = null;
		}
		if ($tag === null) {
			return ['exists' => false, 'id' => $id];
		}
		// groups may assign only a tag that users see but may not assign (NC:apps/dav/lib/SystemTag/SystemTagPlugin.php:297-308)
		$groups = $tag->isUserVisible() && !$tag->isUserAssignable() ? array_values($this->tags->getTagGroups($tag)) : [];
		return ['exists' => true, 'id' => $id, 'displayName' => $tag->getName(), 'userVisible' => $tag->isUserVisible(),
			'userAssignable' => $tag->isUserAssignable(), 'groups' => $groups];
	}

	/** @return list<string> file ids */
	private function carriers(string $userId, string $tagId): array {
		$roots = array_map('strval', array_values($this->folders->reachable($userId)));
		$out = [];
		foreach ($roots === [] ? [] : $this->tagMapper->getTagIdsForObjects($roots, 'files') as $fileId => $tagIds) {
			if (in_array($tagId, array_map('strval', $tagIds), true)) {
				$out[] = (string)$fileId;
			}
		}
		sort($out, SORT_NATURAL);
		return $out;
	}
}
