<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/quickxor_test.php [file to time]
// Checks QuickXorHash against the test vectors of CryptoCult Encryption Desktop's implementation, which the app
// must match, and against a byte-by-byte reference on random data cut into random pieces. With a file argument,
// it also times the hash on that file.

declare(strict_types=1);

require __DIR__ . '/../../lib/Hash/QuickXorHash.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Hash\QuickXorHash;

/** the published algorithm, one byte at a time, as the reference */
function reference(string $data): string {
	$state = array_fill(0, 20, 0);
	$n = strlen($data);
	for ($j = 0; $j < $n; $j++) {
		$bit = (11 * $j) % 160;
		$v = ord($data[$j]) << ($bit & 7);
		$state[$bit >> 3] ^= $v & 0xFF;
		$state[(($bit >> 3) + 1) % 20] ^= ($v >> 8) & 0xFF;
	}
	$len = pack('P', $n);
	for ($i = 0; $i < 8; $i++) {
		$state[12 + $i] ^= ord($len[$i]);
	}
	return base64_encode(pack('C*', ...$state));
}

$vectors = [
	'a' => 'YQAAAAAAAAAAAAAAAQAAAAAAAAA=',
	'b' => 'YgAAAAAAAAAAAAAAAQAAAAAAAAA=',
	'ab' => 'YRADAAAAAAAAAAAAAgAAAAAAAAA=',
	'test' => 'dCjDHOgAAAAAAAAABAAAAAAAAAA=',
	"test delsiho textu nez 120 znaku pro vyzkouseni XOR hashovaciho algoritmu. graegerg. gaerg aergj gyhgb awerjgaerga\r\ngraegjaer gearg aergbaergjbaerj jkgbj." => 'NCvPkbxFuCQbPVEaqtUyE/ynSqs=',
];
foreach ($vectors as $text => $expected) {
	$h = new QuickXorHash();
	$h->update($text);
	$label = strlen($text) <= 4 ? "\"$text\"" : strlen($text) . ' bytes';
	// fixed-name: $label names one of the vectors above
	check($h->base64() === $expected, "test vector $label", $h->base64());
	// fixed-name: as above
	check(reference($text) === $expected, "reference agrees with the test vector $label", reference($text));
}

mt_srand(20261204);
$randomOk = true;
$firstWrong = '';
for ($round = 0; $round < 200 && $randomOk; $round++) {
	$len = mt_rand(0, 5000);
	$data = random_bytes(max($len, 1));
	$data = substr($data, 0, $len);
	$h = new QuickXorHash();
	$pos = 0;
	while ($pos < $len) {
		$piece = mt_rand(1, 700);
		$h->update(substr($data, $pos, $piece));
		$pos += $piece;
	}
	if ($h->base64() !== reference($data)) {
		$firstWrong = "random data, $len bytes, round $round";
		$randomOk = false;
	}
}
check($randomOk, '200 random inputs in random pieces equal the reference', $firstWrong);

if (isset($argv[1])) {
	$f = fopen($argv[1], 'rb');
	$h = new QuickXorHash();
	$t = microtime(true);
	$total = 0;
	while (!feof($f)) {
		$chunk = fread($f, 8 * 1024 * 1024);
		$total += strlen($chunk);
		$h->update($chunk);
	}
	$s = microtime(true) - $t;
	printf("timed: %d bytes in %.2f s = %.0f MB/s, %s\n", $total, $s, $total / $s / 1e6, $h->base64());
}

finish();
