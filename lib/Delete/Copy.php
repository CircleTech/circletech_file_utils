<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

/**
 * One of the places where Nextcloud keeps a file's content: the file itself, a version, a preview, an editor's state; or
 * a key that server-side encryption keeps for it.
 */
class Copy {
	public const FILE = 'file';
	public const VERSION = 'version';
	public const PREVIEW = 'preview';
	public const EDITOR = 'editor';
	public const KEY = 'key';

	/** why a copy can only be deleted, beside those of HiddenLinks: it is not on the server's own storage */
	public const STORAGE = 'storage';

	/** why a key was left: a file is at the place of the one it belongs to and may need it, or the place is not known */
	public const IN_USE = 'in-use';

	/** the row of its hidden link; null for a copy without one */
	public ?PendingCopy $pending = null;
	/** that of its file on the disk when it was found, 0 when that is not known */
	public int $inode = 0;
	/** what became of it: a constant of CopyFinisher, '' before */
	public string $result = '';

	/**
	 * @param list<string|int> $ref what CopyStore removes its name by
	 * @param ?string $path on the server's disk; null when it is not there
	 * @param string $folder the hidden folder for its link
	 * @param string $only why it can only be deleted, not overwritten; '' when it can
	 * @param int $fileId its own id in Nextcloud, under which its previews are kept; 0 for none
	 */
	public function __construct(
		public readonly string $kind,
		public readonly array $ref,
		public readonly ?string $path,
		public readonly string $folder,
		public string $only,
		public readonly int $fileId = 0,
	) {
	}

	public function key(): string {
		return implode('|', $this->ref);
	}

	/**
	 * The keys before all others: without them, nobody can read what the time does not suffice for, and a file that stays
	 * cannot be opened.
	 *
	 * @template T of Copy|PendingCopy
	 * @param array<array-key, T> $copies
	 * @return array<array-key, T>
	 */
	public static function keysFirst(array $copies): array {
		return array_filter($copies, static fn (Copy|PendingCopy $copy): bool => $copy->kind === self::KEY) + $copies;
	}
}
