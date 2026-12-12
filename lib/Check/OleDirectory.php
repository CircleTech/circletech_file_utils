<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * The top level of an OLE2 compound file (the format of .doc, .xls, .ppt, .msi and of password-protected Office
 * files): the root entry's class id and the names of the root's direct children.
 *
 * Only the root's children count: a Word document with an embedded workbook has a "Workbook" stream one level
 * down, and must still be a Word document. Every chain walk is bounded and stops on a loop.
 */
final class OleDirectory {
	public const SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
	private const MAX_DIRECTORY_SECTORS = 4096;
	private const MAX_DIFAT_HOPS = 4096;
	private const MAX_REGULAR_SECTOR = 0xFFFFFFFA;
	private const NO_STREAM = 0xFFFFFFFF;
	private const ENTRY_SIZE = 128;

	/** 16 bytes, as stored */
	public string $rootClassId = '';
	/** @var list<string> */
	public array $rootChildren = [];

	private int $sectorSize = 512;
	private string $header = '';
	/** @var array<int, string> FAT sectors read so far */
	private array $fatCache = [];
	/** @var list<string> the DIFAT continuation sectors read so far, in chain order */
	private array $difatSectors = [];
	private ?int $nextDifatSector = null;
	private int $difatHops = 0;

	private function __construct(
		private readonly ByteSource $source,
	) {
	}

	/** null when the file is not a readable compound file */
	public static function read(ByteSource $source): ?self {
		$ole = new self($source);
		return $ole->load() ? $ole : null;
	}

	public function hasChild(string $name): bool {
		foreach ($this->rootChildren as $n) {
			if (strcasecmp($n, $name) === 0) {
				return true;
			}
		}
		return false;
	}

	private function load(): bool {
		$this->header = $this->source->read(0, 512);
		if (strlen($this->header) < 512 || substr($this->header, 0, 8) !== self::SIGNATURE) {
			return false;
		}
		$shift = self::u16($this->header, 0x1E);
		if ($shift !== 9 && $shift !== 12) {
			return false;
		}
		$this->sectorSize = 1 << $shift;
		$directory = '';
		$visited = [];
		$sector = self::u32($this->header, 0x30);
		while ($sector < self::MAX_REGULAR_SECTOR) {
			if (isset($visited[$sector]) || count($visited) >= self::MAX_DIRECTORY_SECTORS) {
				return false;
			}
			$visited[$sector] = true;
			$data = $this->source->read(($sector + 1) * $this->sectorSize, $this->sectorSize);
			if (strlen($data) < $this->sectorSize) {
				return false;
			}
			$directory .= $data;
			$next = $this->nextSector($sector);
			if ($next === null) {
				return false;
			}
			$sector = $next;
		}
		if (strlen($directory) < self::ENTRY_SIZE || ord($directory[0x42]) !== 5) {
			return false; // entry 0 must be the root
		}
		$count = intdiv(strlen($directory), self::ENTRY_SIZE);
		$this->rootClassId = substr($directory, 0x50, 16);
		$stack = [self::u32($directory, 0x4C)];
		$seen = [];
		while ($stack !== []) {
			$id = array_pop($stack);
			if ($id === self::NO_STREAM || $id <= 0 || $id >= $count || isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;
			$entry = substr($directory, $id * self::ENTRY_SIZE, self::ENTRY_SIZE);
			$nameBytes = min(64, self::u16($entry, 0x40));
			if ($nameBytes >= 2) {
				$this->rootChildren[] = self::utf16Name(substr($entry, 0, $nameBytes - 2));
			}
			$stack[] = self::u32($entry, 0x44);
			$stack[] = self::u32($entry, 0x48);
		}
		return true;
	}

	/** The FAT entry of $sector: the next sector of its chain; null when it cannot be read. */
	private function nextSector(int $sector): ?int {
		$perSector = intdiv($this->sectorSize, 4);
		$fatIndex = intdiv($sector, $perSector);
		$fatSector = $this->fatSector($fatIndex);
		if ($fatSector === null) {
			return null;
		}
		if (!isset($this->fatCache[$fatSector])) {
			if (count($this->fatCache) >= self::MAX_DIRECTORY_SECTORS) {
				return null;
			}
			$data = $this->source->read(($fatSector + 1) * $this->sectorSize, $this->sectorSize);
			if (strlen($data) < $this->sectorSize) {
				return null;
			}
			$this->fatCache[$fatSector] = $data;
		}
		return self::u32($this->fatCache[$fatSector], ($sector % $perSector) * 4);
	}

	/** The sector number of the $index-th FAT sector, from the header's DIFAT or its continuation chain. */
	private function fatSector(int $index): ?int {
		if ($index < 109) {
			$s = self::u32($this->header, 0x4C + $index * 4);
			return $s < self::MAX_REGULAR_SECTOR ? $s : null;
		}
		// the continuation chain is followed only as far as $index needs, and never further than the file has sectors
		$perSector = intdiv($this->sectorSize, 4) - 1;
		$chainIndex = intdiv($index - 109, $perSector);
		$this->nextDifatSector ??= self::u32($this->header, 0x44);
		$maxHops = min(self::MAX_DIFAT_HOPS, intdiv($this->source->size(), $this->sectorSize) + 1);
		while (count($this->difatSectors) <= $chainIndex) {
			$sector = $this->nextDifatSector;
			if ($sector >= self::MAX_REGULAR_SECTOR || ++$this->difatHops > $maxHops) {
				return null; // the chain ends early, loops or is longer than the file
			}
			$data = $this->source->read(($sector + 1) * $this->sectorSize, $this->sectorSize);
			if (strlen($data) < $this->sectorSize) {
				return null;
			}
			$this->difatSectors[] = $data;
			$this->nextDifatSector = self::u32($data, $perSector * 4);
		}
		$s = self::u32($this->difatSectors[$chainIndex], (($index - 109) % $perSector) * 4);
		return $s < self::MAX_REGULAR_SECTOR ? $s : null;
	}

	private static function utf16Name(string $bytes): string {
		$out = '';
		$n = strlen($bytes) - 1;
		for ($i = 0; $i < $n; $i += 2) {
			$c = ord($bytes[$i]) | (ord($bytes[$i + 1]) << 8);
			$out .= $c < 0x80 ? chr($c) : '?';
		}
		return $out;
	}

	private static function u16(string $s, int $at): int {
		return ord($s[$at]) | (ord($s[$at + 1]) << 8);
	}

	private static function u32(string $s, int $at): int {
		return ord($s[$at]) | (ord($s[$at + 1]) << 8) | (ord($s[$at + 2]) << 16) | (ord($s[$at + 3]) << 24);
	}
}
