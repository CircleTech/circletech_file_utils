<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Tails;

use OCA\CircleTechFileUtils\Files\ReadException;

/** Reads the last bytes of an open stream and checks that the stream is as long as Nextcloud records. */
final class TailReader {
	/**
	 * @param resource $stream at its start
	 * @param int $size the size Nextcloud records for the file
	 * @return array{offset: int, data: string} the last min($bytes, $size) bytes and where they start
	 * @throws ReadException SEEK, SHORT or LONG
	 */
	public static function read($stream, int $size, int $bytes): array {
		$offset = max(0, $size - $bytes);
		// a user-space stream wrapper always claims to be seekable; one without stream_seek warns, and the failure
		// is handled here
		if ($offset > 0 && (!stream_get_meta_data($stream)['seekable'] || @fseek($stream, $offset) !== 0)) {
			throw new ReadException(ReadException::SEEK, 'the stream cannot be positioned at ' . $offset);
		}
		$want = $size - $offset;
		$data = $want > 0 ? stream_get_contents($stream, $want) : '';
		if ($data === false || strlen($data) !== $want) {
			throw new ReadException(ReadException::SHORT, 'the stream is shorter than the recorded ' . $size . ' bytes');
		}
		$more = fread($stream, 1);
		if ($more !== false && $more !== '') {
			throw new ReadException(ReadException::LONG, 'the stream is longer than the recorded ' . $size . ' bytes');
		}
		return ['offset' => $offset, 'data' => $data];
	}
}
