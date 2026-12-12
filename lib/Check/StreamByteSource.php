<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * A seekable stream of known size. The stream stays the caller's: this class neither opens nor closes it.
 */
final class StreamByteSource implements ByteSource {
	/** @param resource $stream */
	public function __construct(
		private $stream,
		private readonly int $size,
	) {
		if (!is_resource($stream)) {
			throw new \InvalidArgumentException('not a stream');
		}
	}

	/** Opens a local file for the standalone tests; closes it when the source goes away. */
	public static function forLocalFile(string $path): self {
		$stream = fopen($path, 'rb');
		if ($stream === false) {
			throw new \RuntimeException('cannot open the file');
		}
		$size = filesize($path);
		if ($size === false) {
			fclose($stream);
			throw new \RuntimeException('cannot read the file size');
		}
		$source = new self($stream, $size);
		$source->owned = true;
		return $source;
	}

	private bool $owned = false;

	public function __destruct() {
		if ($this->owned && is_resource($this->stream)) {
			fclose($this->stream);
		}
	}

	public function size(): int {
		return $this->size;
	}

	public function read(int $offset, int $length): string {
		if ($offset < 0 || $length < 0) {
			throw new \RuntimeException('negative offset or length');
		}
		if ($length === 0 || $offset >= $this->size) {
			return '';
		}
		$length = min($length, $this->size - $offset);
		if (fseek($this->stream, $offset) !== 0) {
			throw new \RuntimeException('cannot seek in the file');
		}
		$data = '';
		while (strlen($data) < $length) {
			$piece = fread($this->stream, $length - strlen($data));
			if ($piece === false || $piece === '') {
				// the stream ended before the size it was declared with: the file changed, or a read failed
				throw new \RuntimeException('the file is shorter than its declared size');
			}
			$data .= $piece;
		}
		return $data;
	}
}
