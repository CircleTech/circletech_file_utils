<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

/**
 * What a client asks the inventory for, read strictly from the decoded JSON body: nothing is cast, and a field of
 * another type or shape is refused. A key it does not know is ignored, so that a later client can send more.
 */
final class InventoryRequest {
	public const VERSION = 1;
	public const USERS = 'users';
	public const TEAMS = 'teams';
	public const GROUP_FOLDERS = 'groupFolders';
	public const RULES = 'rules';
	public const SANDBOX = 'sandbox';
	public const TREES = 'trees';
	/** in the order of the answer */
	public const PARTS = [self::USERS, self::TEAMS, self::GROUP_FOLDERS, self::RULES, self::SANDBOX, self::TREES];
	/** the parts with one fingerprint for the whole part; each tree has its own */
	private const FINGERPRINTED = [self::USERS, self::TEAMS];
	/** the longest fingerprint a client may send back; the app's own are shorter */
	private const MAX_FINGERPRINT = 128;

	/**
	 * @param list<string> $parts
	 * @param array<string, string> $known the client's fingerprint by part; a part without one is not there
	 * @param list<string> $full parts to send in full even when unchanged
	 * @param list<array{folderId: int, known: ?string, full: bool}> $trees
	 */
	private function __construct(
		public readonly array $parts,
		public readonly array $known,
		public readonly array $full,
		public readonly ?int $sandboxTagId,
		public readonly array $trees,
	) {
	}

	/**
	 * @param array<array-key, mixed> $body the decoded JSON body
	 * @throws BadInventoryRequest
	 */
	public static function parse(array $body): self {
		if (($body['version'] ?? null) !== self::VERSION) {
			throw new BadInventoryRequest('version', '"version" must be ' . self::VERSION . '.');
		}
		$parts = self::names($body['parts'] ?? null, 'parts', self::PARTS);
		if ($parts === []) {
			throw new BadInventoryRequest('parts', '"parts" must name at least one part.');
		}
		$known = [];
		$given = $body['known'] ?? [];
		if (!is_array($given)) {
			throw new BadInventoryRequest('known', '"known" must be an object.');
		}
		foreach ($given as $part => $fingerprint) {
			if (!in_array($part, self::FINGERPRINTED, true)) {
				throw new BadInventoryRequest('known', '"known" takes "users" and "teams".');
			}
			$fingerprint = self::fingerprint($fingerprint, 'known');
			if ($fingerprint !== null) {
				$known[$part] = $fingerprint;
			}
		}
		// each read only with its part, so that a wrong one without it is no error
		$tagId = in_array(self::SANDBOX, $parts, true) ? $body['sandboxTagId'] ?? null : null;
		return new self(
			$parts,
			$known,
			self::names($body['full'] ?? [], 'full', self::FINGERPRINTED),
			$tagId === null ? null : self::id($tagId, 'sandboxTagId'),
			in_array(self::TREES, $parts, true) ? self::trees($body['trees'] ?? []) : [],
		);
	}

	public function wants(string $part): bool {
		return in_array($part, $this->parts, true);
	}

	/**
	 * @param list<string> $allowed
	 * @return list<string>
	 */
	private static function names(mixed $value, string $field, array $allowed): array {
		if (!is_array($value) || !array_is_list($value)) {
			throw new BadInventoryRequest($field, '"' . $field . '" must be a list.');
		}
		$out = [];
		foreach ($value as $name) {
			if (!is_string($name) || !in_array($name, $allowed, true) || in_array($name, $out, true)) {
				throw new BadInventoryRequest($field, '"' . $field . '" takes these names, each once: ' . implode(', ', $allowed) . '.');
			}
			$out[] = $name;
		}
		return $out;
	}

	/** @return list<array{folderId: int, known: ?string, full: bool}> */
	private static function trees(mixed $value): array {
		if (!is_array($value) || !array_is_list($value)) {
			throw new BadInventoryRequest('trees', '"trees" must be a list.');
		}
		$out = [];
		$seen = [];
		foreach ($value as $tree) {
			if (!is_array($tree)) {
				throw new BadInventoryRequest('trees', 'Each of "trees" must be an object with "folderId".');
			}
			$id = self::id($tree['folderId'] ?? null, 'trees');
			$full = $tree['full'] ?? false;
			if (!is_bool($full)) {
				throw new BadInventoryRequest('trees', '"full" of a tree must be true or false.');
			}
			if (isset($seen[$id])) {
				throw new BadInventoryRequest('trees', '"trees" names a folder twice.');
			}
			$seen[$id] = true;
			$out[] = ['folderId' => $id, 'known' => self::fingerprint($tree['known'] ?? null, 'trees'), 'full' => $full];
		}
		return $out;
	}

	/** JSON gives a number past 2^63-1 as a float, so the type covers the upper end. */
	private static function id(mixed $value, string $field): int {
		if (!is_int($value) || $value < 1) {
			throw new BadInventoryRequest($field, 'An id in "' . $field . '" must be a whole number from 1 to ' . PHP_INT_MAX . '.');
		}
		return $value;
	}

	private static function fingerprint(mixed $value, string $field): ?string {
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_string($value) || strlen($value) > self::MAX_FINGERPRINT) {
			throw new BadInventoryRequest($field, 'A fingerprint must be a text of at most ' . self::MAX_FINGERPRINT . ' characters.');
		}
		return $value;
	}
}
