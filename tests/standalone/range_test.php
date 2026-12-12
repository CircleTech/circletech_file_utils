<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/range_test.php
// Checks the range hash (every algorithm, the time box, joining QuickXorHash digests of consecutive ranges) and
// the tail reader (offsets, whole files, streams shorter or longer than their recorded size, streams that cannot
// seek).

declare(strict_types=1);

require __DIR__ . '/autoload.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Files\ReadException;
use OCA\CircleTechFileUtils\Hash\QuickXorHash;
use OCA\CircleTechFileUtils\Hash\RangeHasher;
use OCA\CircleTechFileUtils\Tails\TailReader;

/** @return resource */
function memoryStream(string $data) {
	$s = fopen('php://temp', 'w+b');
	fwrite($s, $data);
	rewind($s);
	return $s;
}

/** a readable stream that refuses to seek */
final class NoSeekStream {
	public static string $data = '';
	private int $pos = 0;
	/** @var resource|null */
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool {
		return true;
	}

	public function stream_read(int $count): string {
		$chunk = substr(self::$data, $this->pos, $count);
		$this->pos += strlen($chunk);
		return $chunk;
	}

	public function stream_eof(): bool {
		return $this->pos >= strlen(self::$data);
	}
}
stream_wrapper_register('cfunoseek', NoSeekStream::class);

/** @return resource */
function noSeekStream(string $data) {
	NoSeekStream::$data = $data;
	return fopen('cfunoseek://x', 'rb');
}

function quickXor(string $data): string {
	$h = new QuickXorHash();
	$h->update($data);
	return $h->base64();
}

/**
 * Joins the QuickXorHash digests of A and of B into the digest of A followed by B: take the lengths out, turn B's
 * 160-bit state by 11 * |A| bits, XOR, put the total length in. This is what a client does with the answers.
 */
function joinQuickXor(string $digestA, int $lengthA, string $digestB, int $lengthB): string {
	$unLength = static function (string $digest, int $length): array {
		$state = array_values(unpack('C*', base64_decode($digest)));
		$le = pack('P', $length);
		for ($i = 0; $i < 8; $i++) {
			$state[12 + $i] ^= ord($le[$i]);
		}
		return $state;
	};
	$a = $unLength($digestA, $lengthA);
	$b = $unLength($digestB, $lengthB);
	$shift = (11 * ($lengthA % 160)) % 160;
	$joined = $a;
	for ($bit = 0; $bit < 160; $bit++) {
		if (($b[$bit >> 3] >> ($bit & 7)) & 1) {
			$to = ($bit + $shift) % 160;
			$joined[$to >> 3] ^= 1 << ($to & 7);
		}
	}
	$le = pack('P', $lengthA + $lengthB);
	for ($i = 0; $i < 8; $i++) {
		$joined[12 + $i] ^= ord($le[$i]);
	}
	return base64_encode(pack('C*', ...$joined));
}

/** the same bytes on every run, so a failure can be repeated */
function seededBytes(int $n, string $seed): string {
	$out = '';
	for ($i = 0; strlen($out) < $n; $i++) {
		$out .= hash('sha512', $seed . '/' . $i, true);
	}
	return substr($out, 0, $n);
}

$never = 1e18;
$data = seededBytes(3 * 1024 * 1024 + 12345, 'data');
$n = strlen($data);

// every algorithm on ranges at the start, inside, at the end, empty
$ranges = [[0, $n], [0, 1], [7, 1000], [160, 161], [12345, 2 * 1024 * 1024], [$n - 1, 1], [$n, 0], [100, 0]];
foreach ($ranges as [$offset, $length]) {
	$slice = substr($data, $offset, $length);
	foreach (['sha256', 'sha1'] as $algo) {
		$r = RangeHasher::hash(memoryStream($data), $algo, $offset, $length, $never);
		// fixed-name: the algorithm and the range come from the lists above
		check($r['complete'] && $r['length'] === $length && $r['hash'] === hash($algo, $slice), "$algo of [$offset, +$length)", json_encode($r));
	}
	$r = RangeHasher::hash(memoryStream($data), 'quickxor', $offset, $length, $never);
	// fixed-name: the range comes from the list above
	check($r['complete'] && $r['length'] === $length && $r['hash'] === quickXor($slice), "quickxor of [$offset, +$length)", json_encode($r));
}

// the time box: a clock that moves one second per look stops after the first chunk
$big = seededBytes(20 * 1024 * 1024 + 3, 'big');
$t = 0.0;
$clock = static function () use (&$t): float {
	return $t += 1.0;
};
$r = RangeHasher::hash(memoryStream($big), 'sha256', 5, strlen($big) - 5, 0.5, $clock);
check(!$r['complete'] && $r['length'] === 8 * 1024 * 1024, 'time box: one chunk read, then stopped', $r['length'] . ' bytes');
check($r['hash'] === hash('sha256', substr($big, 5, $r['length'])), 'time box: the hash is of the range actually read');

// a caller continues after the time box and joins the QuickXorHash digests
$offset = 0;
$whole = strlen($big);
$joined = null;
$joinedLength = 0;
$requests = 0;
while ($offset < $whole) {
	$t = 0.0;
	$r = RangeHasher::hash(memoryStream($big), 'quickxor', $offset, $whole - $offset, 1.5, $clock);
	$requests++;
	$joined = $joined === null ? $r['hash'] : joinQuickXor($joined, $joinedLength, $r['hash'], $r['length']);
	$joinedLength += $r['length'];
	$offset += $r['length'];
}
check($requests === 2 && $joined === quickXor($big), "quickxor joined from two time-boxed requests equals the whole file's", "$requests requests");

// joining at offsets that are not multiples of 160
$cut = 1234567;
check(joinQuickXor(quickXor(substr($data, 0, $cut)), $cut, quickXor(substr($data, $cut)), $n - $cut) === quickXor($data),
	'quickxor joined at an odd offset equals the whole');

// a stream shorter than the range, and one that cannot seek
try {
	RangeHasher::hash(memoryStream('abc'), 'sha1', 1, 5, $never);
	check(false, 'a short stream is refused as SHORT', 'not refused');
} catch (ReadException $e) {
	check($e->getCode() === ReadException::SHORT, 'a short stream is refused as SHORT', 'code ' . $e->getCode());
}
try {
	RangeHasher::hash(noSeekStream('abcdef'), 'sha1', 2, 2, $never);
	check(false, 'a stream that cannot seek is refused as SEEK', 'not refused');
} catch (ReadException $e) {
	check($e->getCode() === ReadException::SEEK, 'a stream that cannot seek is refused as SEEK', 'code ' . $e->getCode());
}
$r = RangeHasher::hash(noSeekStream('abcdef'), 'sha1', 0, 6, $never);
check($r['hash'] === sha1('abcdef'), 'a stream that cannot seek is still hashed from its start');

// tails
$tail = TailReader::read(memoryStream($data), $n, 65536);
check($tail['offset'] === $n - 65536 && $tail['data'] === substr($data, -65536), 'tail: the last 64 KiB');
$tail = TailReader::read(memoryStream('short file'), 10, 65536);
check($tail['offset'] === 0 && $tail['data'] === 'short file', 'tail: a file shorter than the tail comes whole');
$tail = TailReader::read(memoryStream(''), 0, 65536);
check($tail['offset'] === 0 && $tail['data'] === '', 'tail: an empty file');
$tail = TailReader::read(noSeekStream('0123456789'), 10, 20);
check($tail['data'] === '0123456789', 'tail: a whole file needs no seek');
foreach ([[11, ReadException::SHORT, 'shorter'], [9, ReadException::LONG, 'longer'], [5, ReadException::LONG, 'much longer']] as [$recorded, $code, $what]) {
	try {
		TailReader::read(memoryStream('0123456789'), $recorded, 4);
		// fixed-name: $what comes from the list above
		check(false, "tail: a stream $what than recorded is refused", 'not refused');
	} catch (ReadException $e) {
		// fixed-name: as above
		check($e->getCode() === $code, "tail: a stream $what than recorded is refused", 'code ' . $e->getCode());
	}
}
try {
	TailReader::read(noSeekStream('0123456789'), 10, 4);
	check(false, 'tail: a stream that cannot seek is refused as SEEK', 'not refused');
} catch (ReadException $e) {
	check($e->getCode() === ReadException::SEEK, 'tail: a stream that cannot seek is refused as SEEK', 'code ' . $e->getCode());
}

finish();
