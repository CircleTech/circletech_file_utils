<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Hash;

use OCA\CircleTechFileUtils\Files\ReadException;

/**
 * Hashes a byte range of an open stream within a time box.
 *
 * The range is hashed as data of its own: QuickXorHash counts positions from the range's first byte. A client
 * joins the digests of consecutive ranges, given the length of each, because QuickXorHash is linear. SHA digests
 * of consecutive ranges cannot be joined: a client that needs one SHA digest of a long range asks for a range
 * the server finishes within the time box.
 */
final class RangeHasher {
	public const ALGORITHMS = ['quickxor', 'sha256', 'sha1'];

	private const CHUNK = 8 * 1024 * 1024;

	/**
	 * Hashes [$offset, $offset + $length) of $stream, or the part of it read before $deadline. At least one chunk
	 * is always read, so every call makes progress.
	 *
	 * @param resource $stream
	 * @param float $deadline in the seconds of $clock
	 * @param (callable(): float)|null $clock monotonic seconds; hrtime by default
	 * @return array{length: int, complete: bool, hash: string} the length actually hashed; the hash is base64 for
	 *         QuickXorHash, lower-case hex for SHA
	 * @throws ReadException SEEK or SHORT
	 */
	public static function hash($stream, string $algo, int $offset, int $length, float $deadline, ?callable $clock = null): array {
		if (!in_array($algo, self::ALGORITHMS, true)) {
			throw new \InvalidArgumentException('unknown algorithm ' . $algo);
		}
		$clock ??= static fn (): float => hrtime(true) / 1e9;
		// a user-space stream wrapper always claims to be seekable; one without stream_seek warns, and the failure is
		// handled here
		if ($offset > 0 && (!stream_get_meta_data($stream)['seekable'] || @fseek($stream, $offset) !== 0)) {
			throw new ReadException(ReadException::SEEK, 'the stream cannot be positioned at ' . $offset);
		}
		$quickXor = $algo === 'quickxor' ? new QuickXorHash() : null;
		$sha = $quickXor === null ? hash_init($algo) : null;
		$done = 0;
		while ($done < $length) {
			if ($done > 0 && $clock() >= $deadline) {
				break;
			}
			$data = stream_get_contents($stream, min(self::CHUNK, $length - $done));
			if ($data === false || $data === '') {
				throw new ReadException(ReadException::SHORT, 'the stream ended ' . $done . ' bytes into a range of ' . $length);
			}
			if ($quickXor !== null) {
				$quickXor->update($data);
			} else {
				hash_update($sha, $data);
			}
			$done += strlen($data);
		}
		return [
			'length' => $done,
			'complete' => $done === $length,
			'hash' => $quickXor !== null ? $quickXor->base64() : hash_final($sha),
		];
	}
}
