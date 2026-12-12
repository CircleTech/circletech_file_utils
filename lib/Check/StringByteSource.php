<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/** Content already in memory, e.g. a write that hands over a whole string. */
final class StringByteSource implements ByteSource {
	public function __construct(
		private readonly string $data,
	) {
	}

	public function size(): int {
		return strlen($this->data);
	}

	public function read(int $offset, int $length): string {
		if ($offset < 0 || $length < 0) {
			throw new \RuntimeException('negative offset or length');
		}
		return (string)substr($this->data, $offset, $length);
	}
}
