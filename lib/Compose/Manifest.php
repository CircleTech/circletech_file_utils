<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Compose;

/**
 * What a compose request builds: the new file as a list of byte ranges, in order, each taken from the old file
 * ("old") or from the request body ("new"). Written as `old:0-374671037,new:0-25411`, with inclusive ends as in
 * an HTTP Range header.
 *
 * The old ranges come in ascending order and do not overlap, so the old file is read once from start to end. The
 * new ranges take the body in order, from its first byte to its last, so every uploaded byte is used once.
 */
final class Manifest {
	public const MAX_RANGES = 64;
	/** the codes of parse()'s exceptions, which the caller turns into the user's language */
	public const E_EMPTY = 1;
	public const E_TOO_MANY = 2;
	public const E_SYNTAX = 3;
	public const E_BACKWARDS = 4;
	public const E_OLD_ORDER = 5;
	public const E_NEW_ORDER = 6;
	public const E_NOT_COVERED = 7;
	private const MAX_HEADER_LENGTH = 4096;

	/** @param list<array{source: string, start: int, length: int}> $ranges */
	private function __construct(
		public readonly array $ranges,
	) {
	}

	/**
	 * @throws \InvalidArgumentException with one of the E_ codes and an English message, when the manifest is not one
	 *         of the above
	 */
	public static function parse(string $header, int $bodyLength): self {
		if ($header === '' || strlen($header) > self::MAX_HEADER_LENGTH) {
			throw new \InvalidArgumentException('The manifest is empty or too long.', self::E_EMPTY);
		}
		$parts = explode(',', $header);
		if (count($parts) > self::MAX_RANGES) {
			throw new \InvalidArgumentException('The manifest has more than ' . self::MAX_RANGES . ' ranges.', self::E_TOO_MANY);
		}
		$ranges = [];
		$oldEnd = -1;
		$newNext = 0;
		foreach ($parts as $part) {
			if (preg_match('/^(old|new):(\d{1,18})-(\d{1,18})\z/', $part, $m) !== 1) {
				throw new \InvalidArgumentException('A range must read old:<first>-<last> or new:<first>-<last>.', self::E_SYNTAX);
			}
			$start = (int)$m[2];
			$last = (int)$m[3];
			if ($last < $start) {
				throw new \InvalidArgumentException('A range ends before it starts.', self::E_BACKWARDS);
			}
			if ($m[1] === 'old') {
				if ($start <= $oldEnd) {
					throw new \InvalidArgumentException('The old ranges must be ascending and must not overlap.', self::E_OLD_ORDER);
				}
				$oldEnd = $last;
			} else {
				if ($start !== $newNext) {
					throw new \InvalidArgumentException('The new ranges must take the body in order, without gaps.', self::E_NEW_ORDER);
				}
				$newNext = $last + 1;
			}
			$ranges[] = ['source' => $m[1], 'start' => $start, 'length' => $last - $start + 1];
		}
		if ($newNext !== $bodyLength) {
			throw new \InvalidArgumentException('The new ranges must cover the body exactly.', self::E_NOT_COVERED);
		}
		return new self($ranges);
	}

	/** The size of the file the manifest builds. */
	public function size(): int {
		$size = 0;
		foreach ($this->ranges as $r) {
			$size += $r['length'];
		}
		return $size;
	}

	/** One past the last old byte used; 0 when no old range is used. */
	public function oldEnd(): int {
		$end = 0;
		foreach ($this->ranges as $r) {
			if ($r['source'] === 'old') {
				$end = $r['start'] + $r['length'];
			}
		}
		return $end;
	}

	/** Whether the new file starts with the old file's first $bytes bytes, unchanged and in place. */
	public function keepsPrefix(int $bytes): bool {
		$first = $this->ranges[0];
		return $first['source'] === 'old' && $first['start'] === 0 && $first['length'] >= $bytes;
	}
}
