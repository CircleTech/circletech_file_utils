<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/compose_test.php
// Checks the compose manifest (what it accepts and refuses), the writer that builds the new file from it, and
// the ZIP reader's offset of a named entry, which the CryptoCult container guard relies on.

declare(strict_types=1);

require __DIR__ . '/autoload.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Check\StringByteSource;
use OCA\CircleTechFileUtils\Check\ZipDirectory;
use OCA\CircleTechFileUtils\Compose\Manifest;
use OCA\CircleTechFileUtils\Compose\RangeWriter;
use OCA\CircleTechFileUtils\Files\ReadException;

/** @return resource */
function memoryStream(string $data) {
	$s = fopen('php://temp', 'w+b');
	fwrite($s, $data);
	rewind($s);
	return $s;
}

function seededBytes(int $n, string $seed): string {
	$out = '';
	for ($i = 0; strlen($out) < $n; $i++) {
		$out .= hash('sha512', $seed . '/' . $i, true);
	}
	return substr($out, 0, $n);
}

/** a readable stream that refuses to seek */
final class NoSeekStream {
	public static string $data = '';
	private int $pos = 0;
	/** @var resource|null */
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool {
		$this->pos = 0;
		return true;
	}

	public function stream_read(int $count): string|false {
		$chunk = substr(self::$data, $this->pos, $count);
		$this->pos += strlen($chunk);
		return $chunk;
	}

	public function stream_eof(): bool {
		return $this->pos >= strlen(self::$data);
	}

	/** @return array<string, int> */
	public function stream_stat(): array {
		return [];
	}
}
stream_wrapper_register('noseek', NoSeekStream::class);

function refused(string $header, int $body): bool {
	try {
		Manifest::parse($header, $body);
		return false;
	} catch (\InvalidArgumentException) {
		return true;
	}
}

// ---------------------------------------------------------------- the manifest

$m = Manifest::parse('old:0-9,new:0-4', 5);
check($m->size() === 15 && $m->oldEnd() === 10, 'old:0-9,new:0-4 with 5 body bytes: 15 bytes, old file read to byte 10');
check($m->keepsPrefix(10) && !$m->keepsPrefix(11), 'old:0-9,new:0-4: keeps the first 10 old bytes in place, not 11');
$m = Manifest::parse('old:0-9,new:0-2,old:20-29,new:3-4', 5);
check($m->size() === 25 && $m->oldEnd() === 30, 'old and new ranges interleaved: 25 bytes, old file read to byte 30');
$m = Manifest::parse('new:0-4', 5);
check($m->size() === 5 && $m->oldEnd() === 0 && !$m->keepsPrefix(0), 'only new bytes: no old byte is kept');
$m = Manifest::parse('old:0-99', 0);
check($m->size() === 100, 'only old bytes, empty body (the identity)');
$m = Manifest::parse(implode(',', array_map(static fn (int $i): string => 'old:' . ($i * 10) . '-' . ($i * 10 + 4), range(0, 63))), 0);
check(count($m->ranges) === 64, '64 ranges are accepted');

$bad = [
	'empty' => ['', 0],
	'65 ranges' => [implode(',', array_map(static fn (int $i): string => 'old:' . ($i * 10) . '-' . ($i * 10 + 4), range(0, 64))), 0],
	'a range that ends before it starts' => ['old:5-3', 0],
	'overlapping old ranges' => ['old:0-9,old:5-12', 0],
	'descending old ranges' => ['old:10-12,old:0-3', 0],
	'the same old byte twice' => ['old:0-9,old:9-12', 0],
	'new ranges that skip body bytes' => ['new:1-4', 5],
	'new ranges out of order' => ['new:3-4,new:0-2', 5],
	'new ranges that leave the end of the body' => ['new:0-3', 5],
	'new ranges past the body' => ['new:0-5', 5],
	'a body no range takes' => ['old:0-9', 3],
	'an unknown source' => ['mid:0-9', 0],
	'spaces' => ['old:0-9, new:0-4', 5],
	'a trailing comma' => ['old:0-9,', 0],
	'a trailing newline' => ["old:0-9\n", 0],
	'a sign' => ['old:+0-9', 0],
	'19 digits' => ['old:0-1000000000000000000', 0],
	'an open end' => ['old:10-', 0],
	'a header over 4 KiB' => [str_repeat('old:0-9', 600), 0],
];
foreach ($bad as $what => [$header, $body]) {
	// fixed-name: $what is a key of the list above
	check(refused($header, $body), 'refused: ' . $what, $header);
}

// ---------------------------------------------------------------- the writer

$oldBytes = seededBytes(100000, 'old');
$bodyBytes = seededBytes(3000, 'body');
$m = Manifest::parse('old:0-49999,new:0-999,old:60000-69999,new:1000-2999,old:99990-99999', 3000);
$out = memoryStream('');
$n = RangeWriter::write($m, memoryStream($oldBytes), memoryStream($bodyBytes), $out);
rewind($out);
$expected = substr($oldBytes, 0, 50000) . substr($bodyBytes, 0, 1000) . substr($oldBytes, 60000, 10000)
	. substr($bodyBytes, 1000, 2000) . substr($oldBytes, 99990, 10);
check($n === $m->size() && stream_get_contents($out) === $expected, 'the writer builds exactly the bytes the manifest describes', $n . ' bytes');

$big = seededBytes(20 * 1024 * 1024 + 7, 'big');
$m = Manifest::parse('old:0-' . (strlen($big) - 1) . ',new:0-2', 3);
$out = memoryStream('');
RangeWriter::write($m, memoryStream($big), memoryStream('end'), $out);
rewind($out);
check(hash('sha256', stream_get_contents($out)) === hash('sha256', $big . 'end'), 'an old range longer than one copy chunk (20 MiB)');

try {
	RangeWriter::write(Manifest::parse('old:0-199', 0), memoryStream(str_repeat('x', 150)), memoryStream(''), memoryStream(''));
	check(false, 'an old file shorter than its range: ReadException SHORT', 'not refused');
} catch (ReadException $e) {
	check($e->getCode() === ReadException::SHORT, 'an old file shorter than its range: ReadException SHORT', 'code ' . $e->getCode());
}
try {
	RangeWriter::write(Manifest::parse('new:0-9', 10), memoryStream(''), memoryStream('short'), memoryStream(''));
	check(false, 'a body shorter than its ranges: ReadException SHORT', 'not refused');
} catch (ReadException $e) {
	check($e->getCode() === ReadException::SHORT, 'a body shorter than its ranges: ReadException SHORT', 'code ' . $e->getCode());
}
NoSeekStream::$data = str_repeat('y', 100);
try {
	RangeWriter::write(Manifest::parse('old:10-19', 0), fopen('noseek://x', 'rb'), memoryStream(''), memoryStream(''));
	check(false, 'an old file that cannot seek: ReadException SEEK, no warning', 'not refused');
} catch (ReadException $e) {
	check($e->getCode() === ReadException::SEEK, 'an old file that cannot seek: ReadException SEEK, no warning', 'code ' . $e->getCode());
}

// ---------------------------------------------------------------- the offset of a named ZIP entry

/**
 * A stored ZIP; with $zip64Offsets the central directory gives each local header offset as 0xFFFFFFFF and the
 * real value in a ZIP64 extra field, as writers do for files above 4 GiB.
 *
 * @param list<array{0: string, 1: string}> $entries name, content
 * @return array{0: string, 1: array<string, int>} the ZIP and each name's local header offset
 */
function makeZip(array $entries, bool $zip64Offsets = false): array {
	$out = '';
	$cd = '';
	$offsets = [];
	foreach ($entries as [$name, $data]) {
		$offset = strlen($out);
		$offsets[$name] = $offset;
		$crc = crc32($data);
		$len = strlen($data);
		$out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $len, $len, strlen($name), 0) . $name . $data;
		$extra = $zip64Offsets ? pack('vvP', 0x0001, 8, $offset) : '';
		$cd .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 45, 45, 0, 0, 0, 0, $crc, $len, $len, strlen($name), strlen($extra), 0, 0, 0, 0,
			$zip64Offsets ? 0xFFFFFFFF : $offset) . $name . $extra;
	}
	$cdOffset = strlen($out);
	$out .= $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($cd), $cdOffset, 0);
	return [$out, $offsets];
}

$segments = [['ciphertext-1a2b.0000', seededBytes(3000, 's0')], ['ciphertext-1a2b.0001', seededBytes(1000, 's1')]];
[$zip, $at] = makeZip([...$segments, ['header.pgp', seededBytes(700, 'h')]]);
$dir = ZipDirectory::read(new StringByteSource($zip), true, 'header.pgp');
check($dir !== null && $dir->offset === $at['header.pgp'], 'a container: the offset of header.pgp', (string)($dir?->offset ?? 'null'));
$dir = ZipDirectory::read(new StringByteSource($zip), true, 'HEADER.PGP');
check($dir?->offset === $at['header.pgp'], 'a container: the name compared without regard to case');
$dir = ZipDirectory::read(new StringByteSource($zip), true);
check($dir !== null && $dir->offset === null, 'a container, no name asked for: no offset');

[$zip64, $at64] = makeZip([...$segments, ['header.pgp', seededBytes(700, 'h')]], true);
$dir = ZipDirectory::read(new StringByteSource($zip64), true, 'header.pgp');
check($dir?->offset === $at64['header.pgp'], 'offsets in ZIP64 extra fields: the offset of header.pgp', (string)($dir?->offset ?? 'null'));

$padded = $zip . str_repeat(' ', 5000) . 'CDEC' . pack('P', $at['header.pgp']);
$dir = ZipDirectory::read(new StringByteSource($padded), true, 'header.pgp');
check($dir !== null && $dir->paddedTail && $dir->offset === $at['header.pgp'], 'a container with a padded tail: the same offset');

[$twice] = makeZip([...$segments, ['header.pgp', 'a'], ['header.pgp', 'b']]);
$dir = ZipDirectory::read(new StringByteSource($twice), true, 'header.pgp');
check($dir !== null && $dir->offset === null, 'two entries named header.pgp: no offset');

[$plain] = makeZip($segments);
$dir = ZipDirectory::read(new StringByteSource($plain), true, 'header.pgp');
check($dir !== null && $dir->offset === null && !$dir->hasName('header.pgp'), 'a ZIP without header.pgp: no offset');

// header.pgp must be the last entry: a compose that keeps everything before it keeps every other entry
[$first, $atFirst] = makeZip([['header.pgp', seededBytes(700, 'h')], ...$segments]);
$dir = ZipDirectory::read(new StringByteSource($first), true, 'header.pgp');
check($dir !== null && $atFirst['header.pgp'] === 0 && $dir->offset === null, 'header.pgp as the first entry: no offset');
[$middle] = makeZip([$segments[0], ['header.pgp', seededBytes(700, 'h')], $segments[1]]);
$dir = ZipDirectory::read(new StringByteSource($middle), true, 'header.pgp');
check($dir !== null && $dir->offset === null, 'header.pgp between two entries: no offset');
[$middle64] = makeZip([$segments[0], ['header.pgp', seededBytes(700, 'h')], $segments[1]], true);
$dir = ZipDirectory::read(new StringByteSource($middle64), true, 'header.pgp');
check($dir !== null && $dir->offset === null, 'header.pgp between two entries, offsets in ZIP64 extra fields: no offset');

// the directory names an offset where no local header starts
$cdStart = strrpos($zip, "PK\x01\x02");
$broken = substr_replace($zip, pack('V', $at['header.pgp'] + 1), $cdStart + 42, 4);
$dir = ZipDirectory::read(new StringByteSource($broken), true, 'header.pgp');
check($dir !== null && $dir->offset === null, 'an offset without a local header there: no offset');

// a ZIP64 marker without the extra field
$cdStart = strrpos($zip, "PK\x01\x02");
$noExtra = substr_replace($zip, pack('V', 0xFFFFFFFF), $cdStart + 42, 4);
$dir = ZipDirectory::read(new StringByteSource($noExtra), true, 'header.pgp');
check($dir !== null && $dir->offset === null, 'a full 32-bit offset without a ZIP64 extra field: no offset');

finish();
