<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * Random access to the bytes of one file, for the content checks. The checks read a few small pieces, never the
 * whole file.
 */
interface ByteSource {
	/** the file's size in bytes */
	public function size(): int;

	/**
	 * Up to $length bytes from $offset; fewer only at the end of the file.
	 *
	 * @throws \RuntimeException when the file cannot be read
	 */
	public function read(int $offset, int $length): string;
}
