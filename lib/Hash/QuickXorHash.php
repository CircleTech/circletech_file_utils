<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Hash;

/**
 * Microsoft's QuickXorHash, as OneDrive documents it
 * (https://learn.microsoft.com/en-us/onedrive/developer/code-snippets/quickxorhash):
 * a 160-bit state; byte j of the data is XORed in at bit (11 * j) mod 160; the finished digest has the data
 * length, 64-bit little-endian, XORed into its last 8 bytes.
 *
 * Bit (11 * j) mod 160 depends only on j mod 160 (11 * 160 is a multiple of 160). So the bytes are first folded
 * into 160 slots, one per j mod 160, with PHP's string XOR (which runs in C), and placed into the state once at
 * the end. A byte-by-byte loop in PHP would manage only a few MB/s.
 */
final class QuickXorHash {
	private const WIDTH_BYTES = 20; // 160 bits
	private const SHIFT = 11;
	private const SLOTS = 160;      // the period of the bit positions, in bytes

	/** XOR of all bytes so far, by their index modulo 160 */
	private string $slots;
	private int $length = 0;

	public function __construct() {
		$this->slots = str_repeat("\0", self::SLOTS);
	}

	public function update(string $data): void {
		$n = strlen($data);
		if ($n === 0) {
			return;
		}
		$phase = $this->length % self::SLOTS;
		$this->length += $n;
		$folded = self::fold($data);
		// byte c of $data is byte (old length + c) overall: its slot is (phase + c) mod 160
		if ($phase !== 0) {
			$folded = substr($folded, self::SLOTS - $phase) . substr($folded, 0, self::SLOTS - $phase);
		}
		$this->slots ^= $folded;
	}

	/** the 20-byte digest; the object can take more data afterwards */
	public function digest(): string {
		$state = array_fill(0, self::WIDTH_BYTES, 0);
		for ($k = 0; $k < self::SLOTS; $k++) {
			$b = ord($this->slots[$k]);
			if ($b === 0) {
				continue;
			}
			$bit = (self::SHIFT * $k) % (self::WIDTH_BYTES * 8);
			$index = $bit >> 3;
			$v = $b << ($bit & 7);
			$state[$index] ^= $v & 0xFF;
			$state[($index + 1) % self::WIDTH_BYTES] ^= ($v >> 8) & 0xFF;
		}
		$length = pack('P', $this->length); // 64-bit little-endian
		for ($i = 0; $i < 8; $i++) {
			$state[self::WIDTH_BYTES - 8 + $i] ^= ord($length[$i]);
		}
		return pack('C*', ...$state);
	}

	public function base64(): string {
		return base64_encode($this->digest());
	}

	/** XOR of all 160-byte blocks of $data, the last one padded with zeros */
	private static function fold(string $data): string {
		$n = strlen($data);
		$rest = $n % self::SLOTS;
		if ($rest !== 0) {
			$data .= str_repeat("\0", self::SLOTS - $rest);
		}
		$blocks = intdiv(strlen($data), self::SLOTS);
		while ($blocks > 1) {
			$half = intdiv($blocks, 2);
			$halfBytes = $half * self::SLOTS;
			$folded = substr($data, 0, $halfBytes) ^ substr($data, $halfBytes, $halfBytes);
			if ($blocks % 2 === 1) {
				// the odd last block goes into the first slot block
				$folded = (substr($folded, 0, self::SLOTS) ^ substr($data, 2 * $halfBytes, self::SLOTS))
					. substr($folded, self::SLOTS);
			}
			$data = $folded;
			$blocks = $half;
		}
		return $data;
	}
}
