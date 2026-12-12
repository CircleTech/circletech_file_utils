<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Compose;

use OCA\CircleTechFileUtils\Files\ReadException;

/** Writes the file a manifest describes, from the old file's stream and the body's. */
final class RangeWriter {
	private const CHUNK = 8 * 1024 * 1024;

	/**
	 * @param resource $old the old file, seekable
	 * @param resource $body the request body, at its start
	 * @param resource $target where the new file is written
	 * @return int the bytes written
	 * @throws ReadException SEEK or SHORT when the old file cannot give a range, SHORT when the body cannot
	 * @throws \RuntimeException when the target takes fewer bytes than it was given
	 */
	public static function write(Manifest $manifest, $old, $body, $target): int {
		$written = 0;
		foreach ($manifest->ranges as $range) {
			if ($range['source'] === 'old') {
				$meta = stream_get_meta_data($old);
				// a user-space stream that cannot seek raises a warning instead of returning -1
				if (!$meta['seekable'] || @fseek($old, $range['start']) !== 0) {
					throw new ReadException(ReadException::SEEK, 'cannot seek to ' . $range['start']);
				}
				$written += self::copy($old, $target, $range['length'], 'the old file');
			} else {
				$written += self::copy($body, $target, $range['length'], 'the body');
			}
		}
		return $written;
	}

	/**
	 * @param resource $from
	 * @param resource $to
	 */
	private static function copy($from, $to, int $length, string $what): int {
		$left = $length;
		while ($left > 0) {
			$data = fread($from, min(self::CHUNK, $left));
			if ($data === false || $data === '') {
				throw new ReadException(ReadException::SHORT, $what . ' ended ' . $left . ' bytes early');
			}
			$put = fwrite($to, $data);
			if ($put !== strlen($data)) {
				throw new \RuntimeException('the part file took ' . (int)$put . ' of ' . strlen($data) . ' bytes');
			}
			$left -= strlen($data);
		}
		return $length;
	}
}
