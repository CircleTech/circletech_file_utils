<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

use OCP\Files\DavUtil;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IURLGenerator;

/**
 * The file trees of Team Folders in the calling account's view: the items and values that a PROPFIND of each folder by
 * the same account gives, in one answer.
 *
 * The answer has two limits, MAX_ITEMS and MAX_SECONDS, over all trees of a request. The first tree is never put off, so
 * that a client that asks for the remaining ones first next time always gets on.
 */
class TreeReader {
	/** items in one answer, and in one tree */
	public const MAX_ITEMS = 50000;
	/** after this, no further folder is listed; below the 60 s that proxies commonly allow */
	public const MAX_SECONDS = 25;
	/** Folders are listed down to this level below the root; a folder one level deeper makes the tree "too_deep". */
	public const MAX_DEPTH = 32;
	/** The part of PHP's memory limit the items may fill; the rest is for writing the answer. */
	private const MEMORY_SHARE = 0.6;

	private float $deadline = 0;
	private int $memory = PHP_INT_MAX;
	private string $base = '';
	private int $prefix = 0;
	/** @var list<array<string, mixed>> */
	private array $items = [];
	/** @var list<string> */
	private array $unread = [];
	private bool $tooDeep = false;

	public function __construct(
		private GroupFoldersReader $folders,
		private IRootFolder $rootFolder,
		private IURLGenerator $urlGenerator,
		private FailureLog $failures,
	) {
	}

	/**
	 * @param list<array{folderId: int, known: ?string, full: bool}> $wanted
	 * @return list<array<string, mixed>> an entry per folder, in the same order
	 * @throws Unsupported
	 */
	public function read(string $userId, array $wanted): array {
		$this->deadline = microtime(true) + self::MAX_SECONDS;
		$limit = ini_parse_quantity((string)ini_get('memory_limit'));
		$this->memory = $limit > 0 ? (int)($limit * self::MEMORY_SHARE) : PHP_INT_MAX;
		$out = [];
		$left = self::MAX_ITEMS;
		foreach ($wanted as $i => $tree) {
			$entry = ['folderId' => $tree['folderId']];
			// with no room left, only a tree the client may have already is worth reading
			$cannotFit = $left <= 0 && ($tree['known'] === null || $tree['full']);
			if ($i > 0 && ($cannotFit || $this->stopped() !== null)) {
				$out[] = $entry + ['deferred' => true];
				continue;
			}
			try {
				$root = $this->folders->root($userId, $tree['folderId']);
				if ($root === null) {
					$out[] = $entry + ['reachable' => false];
					continue;
				}
				$given = $this->tree($root, $userId, $tree);
			} catch (Unsupported $e) {
				throw $e;
			} catch (\Exception $e) {
				// one folder that fails does not take the others with it
				$this->failures->note('the tree of Team Folder ' . $tree['folderId'], $e);
				$given = ['complete' => false, 'reason' => 'unreadable', 'unread' => [], 'items' => []];
			}
			$count = count($given['items'] ?? []);
			if ($i > 0 && ($count > $left || in_array($given['reason'] ?? null, ['too_slow', 'too_many'], true))) {
				// asked for first next time, it has the whole request to itself
				$out[] = $entry + ['deferred' => true];
				continue;
			}
			$left -= $count;
			$out[] = $entry + $given;
		}
		return $out;
	}

	/**
	 * @param array{folderId: int, known: ?string, full: bool} $wanted
	 * @return array<string, mixed>
	 */
	private function tree(Folder $root, string $userId, array $wanted): array {
		$files = $this->rootFolder->getUserFolder($userId);
		// as WebDAV forms the address of a file (NC:remote.php:157)
		$this->base = $this->urlGenerator->getWebroot() . '/remote.php/dav/files/' . self::encodePath($userId);
		$this->prefix = strlen($files->getPath());
		$this->items = [];
		$this->unread = [];
		$this->tooDeep = false;
		$children = $this->children($root);
		if ($children === null) {
			// WebDAV would not list even the root
			return ['complete' => false, 'reason' => 'unreadable', 'unread' => [$this->path($root)], 'items' => []];
		}
		$stopped = $this->stopped() ?? $this->walk($root, GroupFoldersReader::parentOf($root, $files), null, $children, 0);
		$items = $this->items;
		$this->items = [];
		if ($stopped !== null && $stopped !== 'unreadable') {
			return ['complete' => false, 'reason' => $stopped];
		}
		if ($stopped === 'unreadable') {
			return ['complete' => false, 'reason' => 'unreadable', 'unread' => [$this->path($root)], 'items' => []];
		}
		if ($this->unread !== []) {
			return ['complete' => false, 'reason' => 'unreadable', 'unread' => $this->unread, 'items' => $items];
		}
		if ($this->tooDeep) {
			return ['complete' => false, 'reason' => 'too_deep', 'items' => $items];
		}
		$fingerprint = Fingerprint::of(InventoryRequest::TREES, $items);
		$matched = $wanted['known'] !== null && hash_equals($fingerprint, $wanted['known']);
		if ($matched && !$wanted['full']) {
			return ['fingerprint' => $fingerprint, 'unchanged' => true];
		}
		return ['fingerprint' => $fingerprint, 'unchanged' => false, 'matched' => $matched, 'complete' => true, 'items' => $items];
	}

	/**
	 * Adds a node and all below it, parents first. WebDAV counts the entries of every subfolder when it lists a folder,
	 * so a subfolder that cannot be listed fails the folder it lies in: what was added below that folder is then taken
	 * back, and the folder is named in $unread.
	 *
	 * @param list<Node> $children what $node holds; nothing for a file
	 * @return string|null why the walk stopped: a limit, or "unreadable" when the root itself fails; null when it did not
	 */
	private function walk(Node $node, Node $parent, ?string $parentId, array $children, int $depth): ?string {
		if (count($this->items) >= self::MAX_ITEMS) {
			return 'too_many';
		}
		$id = (string)$node->getId();
		$this->items[] = $this->item($node, $parent, $id, $parentId, $children);
		if ($depth > self::MAX_DEPTH && $node instanceof Folder) {
			// its entries were counted, but the tree ends here
			$this->tooDeep = true;
			return null;
		}
		$start = count($this->items);
		$unread = count($this->unread);
		foreach ($children as $child) {
			$inside = [];
			if ($child instanceof Folder) {
				$stopped = $this->stopped();
				if ($stopped !== null) {
					return $stopped;
				}
				$inside = $this->children($child);
				if ($inside === null) {
					if ($parentId === null) {
						return 'unreadable';
					}
					array_splice($this->items, $start);
					array_splice($this->unread, $unread);
					$this->unread[] = $this->path($node);
					return null;
				}
			}
			$stopped = $this->walk($child, $node, $id, $inside, $depth + 1);
			if ($stopped !== null) {
				return $stopped;
			}
		}
		return null;
	}

	/**
	 * What a folder holds, sorted by file id so that the order is the same every time; null when WebDAV could not list it.
	 *
	 * @return list<Node>|null
	 */
	private function children(Folder $folder): ?array {
		if (!$folder->isReadable()) {
			// getDirectoryListing() would answer an empty list (NC:lib/private/Files/View.php:1541-1543)
			return null;
		}
		try {
			$children = array_values($folder->getDirectoryListing());
		} catch (\Exception) {
			return null;
		}
		usort($children, static fn (Node $a, Node $b): int => $a->getId() <=> $b->getId());
		return $children;
	}

	/**
	 * Each value as WebDAV gives it (NC:apps/dav/lib/Connector/Sabre/FilesPlugin.php, Node.php, File.php).
	 *
	 * @param list<Node> $children
	 * @return array<string, mixed>
	 */
	private function item(Node $node, Node $parent, string $id, ?string $parentId, array $children): array {
		$folder = $node instanceof Folder;
		$item = [
			'fileId' => $id,
			'parentId' => $parentId,
			'isRoot' => $parentId === null,
			'path' => $this->path($node),
			'name' => $node->getName(),
			'isFolder' => $folder,
			'mimeType' => $folder ? null : $node->getMimetype(),
			'etag' => '"' . $node->getEtag() . '"',
			'size' => $node->getSize(),
			'permissions' => DavUtil::getDavPermissions($node, $parent),
			'ownerId' => $node->getOwner()?->getUID(),
			'mtime' => $node->getMTime(),
			'creationTime' => $node->getCreationTime(),
		];
		if ($folder) {
			$folders = count(array_filter($children, static fn (Node $child): bool => $child instanceof Folder));
			$item['folderCount'] = $folders;
			$item['fileCount'] = count($children) - $folders;
		}
		return $item;
	}

	private function path(Node $node): string {
		return $this->base . self::encodePath(substr($node->getPath(), $this->prefix)) . ($node instanceof Folder ? '/' : '');
	}

	/**
	 * A path in the form WebDAV gives it: Sabre\HTTP\encodePath(), which leaves brackets, ":" and "@" and writes the rest in
	 * lower-case hex (NC:3rdparty/sabre/http/lib/functions.php:371-376).
	 */
	public static function encodePath(string $path): string {
		return (string)preg_replace_callback('/[^A-Za-z0-9_\-.~()\/:@]/', static fn (array $m): string => sprintf('%%%02x', ord($m[0])), $path);
	}

	/** The limit that is reached: time, or the memory that the answer needs; null when there is none. */
	private function stopped(): ?string {
		if (microtime(true) >= $this->deadline) {
			return 'too_slow';
		}
		return memory_get_usage() > $this->memory ? 'too_many' : null;
	}
}
