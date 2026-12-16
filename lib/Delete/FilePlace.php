<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

/**
 * Where a file was when a run took it up. Every hidden link's row holds it: Nextcloud's record of a file can be lost
 * while the file stays, so the hourly job looks here before it takes a file for deleted.
 */
class FilePlace {
	public function __construct(
		/** its storage and path in Nextcloud's file cache */
		public readonly int $storageId,
		public readonly string $path,
		/** its path on the server's disk; '' when it is not there */
		public readonly string $onDisk,
		/** 0 when that is not known */
		public readonly int $inode,
		/** whether a move to the trash, or back, gives it another id, so that a lost record does not tell of a deletion */
		public readonly bool $idChanges,
	) {
	}

	public function toJson(): string {
		return json_encode([$this->storageId, $this->path, $this->onDisk, $this->inode, $this->idChanges],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	/** @throws \JsonException|\UnexpectedValueException */
	public static function fromJson(string $json): self {
		$values = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
		if (!is_array($values) || count($values) !== 5) {
			throw new \UnexpectedValueException('not the place of a file: ' . $json);
		}
		[$storageId, $path, $onDisk, $inode, $idChanges] = array_values($values);
		return new self((int)$storageId, (string)$path, (string)$onDisk, (int)$inode, (bool)$idChanges);
	}
}
