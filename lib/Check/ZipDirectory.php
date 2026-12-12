<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * The central directory of a ZIP file, read with fixed bounds: the end record is searched in the last 65,577
 * bytes (record, longest comment, ZIP64 locator), ZIP64 is followed, and of a directory longer than 8 MiB the
 * first 8 MiB and the last 64 KiB are read (a CryptoCult container lists header.pgp last).
 *
 * Some writers end a ZIP with padding: the CryptoCult container writer, when it uploads in pieces, may fill the
 * space behind the end record with spaces and close the file with a 12-byte trailer ("CDEC" + a 64-bit offset).
 * read() with $allowPaddedTail tries that form too, after the strict one fails.
 */
final class ZipDirectory {
	public const MAX_DIRECTORY_BYTES = 8 * 1024 * 1024;
	public const MAX_ENTRIES = 200000;
	private const DIRECTORY_TAIL_BYTES = 64 * 1024;
	private const END_RECORD_SIZE = 22;
	private const MAX_COMMENT = 65535;
	private const ZIP64_LOCATOR_SIZE = 20;
	private const MAX_PADDING = 1024 * 1024;
	private const TRAILER_SIZE = 12;

	/** @var list<string> entry names, in directory order */
	public array $names = [];
	/** the directory was longer than the bounds; $names holds its first part, $tailNames entries from its end */
	public bool $truncated = false;
	/** @var list<string> */
	public array $tailNames = [];
	/** the end record was found only after removing the padded tail */
	public bool $paddedTail = false;
	public bool $zip64 = false;
	public int $entryCount = 0;
	/**
	 * Where the local header of the entry named by read()'s $offsetOf starts. Null unless the directory was read
	 * whole, exactly one entry has that name, it is the last entry in the file (every other local header starts
	 * before it), and a local header signature is found there.
	 */
	public ?int $offset = null;

	private function __construct() {
	}

	/**
	 * Null when no consistent end record is found.
	 *
	 * @param string|null $offsetOf an entry name (compared without regard to case) whose local header offset to find
	 */
	public static function read(ByteSource $source, bool $allowPaddedTail, ?string $offsetOf = null): ?self {
		$size = $source->size();
		$found = self::findEndRecord($source, $size);
		$padded = false;
		if ($found === null && $allowPaddedTail) {
			$end = self::endWithoutPaddedTail($source, $size);
			if ($end !== null && $end < $size) {
				$found = self::findEndRecord($source, $end);
				$padded = $found !== null;
			}
		}
		if ($found === null) {
			return null;
		}
		[$eocdPos, $eocd] = $found;
		$fields = unpack('vdisk/vcdDisk/ventriesDisk/ventries/VcdSize/VcdOffset', substr($eocd, 4, 16));
		$entries = $fields['entries'];
		$cdSize = $fields['cdSize'];
		$cdOffset = $fields['cdOffset'];
		$limit = $eocdPos;
		$zip64 = false;
		if ($entries === 0xFFFF || $cdSize === 0xFFFFFFFF || $cdOffset === 0xFFFFFFFF) {
			$z = self::readZip64($source, $eocdPos);
			if ($z !== null) {
				[$entries, $cdSize, $cdOffset, $limit] = $z;
				$zip64 = true;
			} elseif ($cdSize === 0xFFFFFFFF || $cdOffset === 0xFFFFFFFF) {
				return null;
			}
			// else exactly 65,535 entries in a plain ZIP: the 16-bit count is the count
		}
		if ($cdOffset < 0 || $cdSize < 0 || $cdOffset + $cdSize > $limit) {
			return null;
		}
		$dir = new self();
		$dir->paddedTail = $padded;
		$dir->zip64 = $zip64;
		$dir->entryCount = $entries;
		$toRead = min($cdSize, self::MAX_DIRECTORY_BYTES);
		$dir->truncated = $toRead < $cdSize;
		$data = $source->read($cdOffset, $toRead);
		$offsets = [];
		// the highest local header offset of the other entries; false once one cannot be read
		$othersEnd = -1;
		$pos = 0;
		$len = strlen($data);
		while ($pos + 46 <= $len) {
			if (count($dir->names) >= self::MAX_ENTRIES) {
				$dir->truncated = true;
				break;
			}
			if (substr($data, $pos, 4) !== "PK\x01\x02") {
				if (!$dir->truncated) {
					return null; // a damaged directory
				}
				break;
			}
			$h = unpack('vnameLen/vextraLen/vcommentLen', substr($data, $pos + 28, 6));
			$next = $pos + 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
			if ($next > $len) {
				if (!$dir->truncated) {
					return null;
				}
				break;
			}
			$dir->names[] = self::entryName(substr($data, $pos + 46, $h['nameLen']));
			if ($offsetOf !== null) {
				$at = self::localHeaderOffset(substr($data, $pos, $next - $pos), $h['nameLen'], $h['extraLen']);
				if (strcasecmp(end($dir->names), $offsetOf) === 0) {
					$offsets[] = $at;
				} elseif ($othersEnd !== false) {
					$othersEnd = $at === null ? false : max($othersEnd, $at);
				}
			}
			$pos = $next;
		}
		if (!$dir->truncated && count($offsets) === 1 && $offsets[0] !== null && $offsets[0] < $cdOffset
			&& $othersEnd !== false && $othersEnd < $offsets[0] && $source->read($offsets[0], 4) === "PK") {
			$dir->offset = $offsets[0];
		}
		if ($dir->truncated && $cdSize > $toRead) {
			$tailStart = $cdOffset + $cdSize - min(self::DIRECTORY_TAIL_BYTES, $cdSize - $toRead);
			$dir->tailNames = self::entriesEndingExactly($source->read($tailStart, $cdOffset + $cdSize - $tailStart));
		}
		return $dir;
	}

	/**
	 * The names of the entries in a piece cut from the end of a directory: from the first entry header whose chain
	 * of entries ends exactly at the end of the piece.
	 *
	 * @return list<string>
	 */
	private static function entriesEndingExactly(string $data): array {
		$len = strlen($data);
		for ($start = strpos($data, "PK\x01\x02"); $start !== false; $start = strpos($data, "PK\x01\x02", $start + 1)) {
			$names = [];
			$pos = $start;
			while ($pos + 46 <= $len && substr($data, $pos, 4) === "PK\x01\x02") {
				$h = unpack('vnameLen/vextraLen/vcommentLen', substr($data, $pos + 28, 6));
				$names[] = self::entryName(substr($data, $pos + 46, $h['nameLen']));
				$pos += 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
			}
			if ($pos === $len) {
				return $names;
			}
		}
		return [];
	}

	/**
	 * The local header offset of one central directory entry, from its ZIP64 extra field when the 32-bit field is
	 * full; null when that field is missing.
	 */
	private static function localHeaderOffset(string $entry, int $nameLen, int $extraLen): ?int {
		$f = unpack('Vcompressed/Vuncompressed', substr($entry, 20, 8));
		$offset = unpack('V', substr($entry, 42, 4))[1];
		if ($offset !== 0xFFFFFFFF) {
			return $offset;
		}
		$extra = substr($entry, 46 + $nameLen, $extraLen);
		for ($p = 0; $p + 4 <= strlen($extra); $p += 4 + $size) {
			['id' => $id, 'size' => $size] = unpack('vid/vsize', substr($extra, $p, 4));
			if ($id !== 0x0001) {
				continue;
			}
			// the ZIP64 fields present, in this order: uncompressed size, compressed size, local header offset
			$at = ($f['uncompressed'] === 0xFFFFFFFF ? 8 : 0) + ($f['compressed'] === 0xFFFFFFFF ? 8 : 0);
			if ($at + 8 > $size || $p + 4 + $at + 8 > strlen($extra)) {
				return null;
			}
			$value = unpack('P', substr($extra, $p + 4 + $at, 8))[1];
			return $value >= 0 ? $value : null;
		}
		return null;
	}

	/** Some writers separate folders with backslashes; ZIP uses "/". */
	private static function entryName(string $raw): string {
		return str_replace('\\', '/', $raw);
	}

	public function hasName(string $name): bool {
		foreach ([...$this->names, ...$this->tailNames] as $n) {
			if (strcasecmp($n, $name) === 0) {
				return true;
			}
		}
		return false;
	}

	public function hasNamePrefix(string $prefix): bool {
		foreach ($this->names as $n) {
			if (strncasecmp($n, $prefix, strlen($prefix)) === 0) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The end record whose comment reaches exactly to $end.
	 *
	 * @return array{0: int, 1: string}|null position and the 22 bytes of the record
	 */
	private static function findEndRecord(ByteSource $source, int $end): ?array {
		if ($end < self::END_RECORD_SIZE) {
			return null;
		}
		$windowStart = max(0, $end - self::END_RECORD_SIZE - self::MAX_COMMENT - self::ZIP64_LOCATOR_SIZE);
		$window = $source->read($windowStart, $end - $windowStart);
		for ($i = strlen($window) - self::END_RECORD_SIZE; $i >= 0; $i--) {
			$i = strrpos(substr($window, 0, $i + 4), "PK\x05\x06");
			if ($i === false) {
				return null;
			}
			$commentLen = unpack('v', substr($window, $i + 20, 2))[1];
			if ($i + self::END_RECORD_SIZE + $commentLen === strlen($window)) {
				return [$windowStart + $i, substr($window, $i, self::END_RECORD_SIZE)];
			}
		}
		return null;
	}

	/** The end of the data before a padded tail (trailer, then spaces), or null if there is no such tail. */
	private static function endWithoutPaddedTail(ByteSource $source, int $size): ?int {
		$end = $size;
		if ($size >= self::TRAILER_SIZE && $source->read($size - self::TRAILER_SIZE, 4) === 'CDEC') {
			$end -= self::TRAILER_SIZE;
		}
		$stripped = 0;
		while ($end > 0 && $stripped < self::MAX_PADDING) {
			$chunk = min(65536, $end, self::MAX_PADDING - $stripped);
			$data = $source->read($end - $chunk, $chunk);
			if ($data === '') {
				return null;
			}
			$trimmed = rtrim($data, ' ');
			$spaces = strlen($data) - strlen($trimmed);
			$end -= $spaces;
			$stripped += $spaces;
			if ($trimmed !== '') {
				break;
			}
		}
		return $end === $size ? null : $end;
	}

	/** @return array{0: int, 1: int, 2: int, 3: int}|null entries, directory size, directory offset, limit */
	private static function readZip64(ByteSource $source, int $eocdPos): ?array {
		if ($eocdPos < self::ZIP64_LOCATOR_SIZE) {
			return null;
		}
		$locator = $source->read($eocdPos - self::ZIP64_LOCATOR_SIZE, self::ZIP64_LOCATOR_SIZE);
		if (strlen($locator) < self::ZIP64_LOCATOR_SIZE || substr($locator, 0, 4) !== "PK\x06\x07") {
			return null;
		}
		$recordPos = unpack('P', substr($locator, 8, 8))[1];
		if ($recordPos < 0 || $recordPos + 56 > $eocdPos - self::ZIP64_LOCATOR_SIZE) {
			return null;
		}
		$record = $source->read($recordPos, 56);
		if (strlen($record) < 56 || substr($record, 0, 4) !== "PK\x06\x06") {
			return null;
		}
		$f = unpack('Pentries/PcdSize/PcdOffset', substr($record, 32, 24));
		return [$f['entries'], $f['cdSize'], $f['cdOffset'], $recordPos];
	}
}
