<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/exempt_notes_test.php
// Checks the header that tells Files what was accepted only because of an exemption (X-CFU-Exempt): its entries, and
// that it stays within its size whatever the names are.

declare(strict_types=1);

require __DIR__ . '/autoload.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Filter\ExemptNotes;

/** @param list<array{0: int, 1: string, 2: string}> $writes rule id, rule name, path */
function headerOf(array $writes): string {
	$notes = new ExemptNotes();
	foreach ($writes as [$id, $name, $path]) {
		$notes->add($id, $name, $path);
	}
	return $notes->value();
}

/** @return list<array<string, mixed>>|null */
function entries(string $value): ?array {
	$json = base64_decode($value, true);
	return $json === false ? null : json_decode($json, true);
}

check(headerOf([]) === '', 'nothing noted: an empty value', headerOf([]));

$one = entries(headerOf([[7, 'Only PDF', '/alice/files/Docs/report.docx']]));
check(count($one ?? []) === 1 && array_diff_key($one[0], ['key' => 1]) === ['rule' => 7, 'ruleName' => 'Only PDF', 'item' => 'report.docx', 'count' => 1],
	'one file: the rule, its name, the name of the file without its folders, the number 1', (string)json_encode($one));
check(preg_match('/^[0-9a-f]{8}$/', (string)($one[0]['key'] ?? '')) === 1, 'the key of the items: eight hexadecimal digits', (string)json_encode($one));

$twice = entries(headerOf([[7, 'Only PDF', '/a/files/x.txt'], [7, 'Only PDF', '/a/files/x.txt']]));
check(($twice[0]['count'] ?? 0) === 1, 'the same path noted twice in one request counts once', (string)json_encode($twice));

$two = entries(headerOf([[7, 'Only PDF', '/a/files/x.txt'], [7, 'Only PDF', '/a/files/y.txt'], [9, 'No ZIP', '/a/files/x.txt']]));
check(array_map(static fn (array $e): array => [$e['rule'], $e['item'], $e['count']], $two ?? []) === [[7, 'x.txt', 2], [9, 'x.txt', 1]],
	'two files under one rule and one under another: an entry per rule, with the first file and the number', (string)json_encode($two));

$key = static fn (string $path): string => (string)(entries(headerOf([[7, 'R', $path]]))[0]['key'] ?? '');
check($key('/a/files/x.txt') === $key('/a/files/x.txt') && $key('/a/files/x.txt') !== $key('/a/files/d/x.txt'),
	'the key: the same for the same path, another for the same name in another folder', $key('/a/files/x.txt') . ' ' . $key('/a/files/d/x.txt'));

$names = [
	'quotes, HTML and a backslash' => '"<b>\ & \'x\'.txt',
	'Czech' => 'Příliš žluťoučký kůň.txt',
	'an emoji' => "\u{1F4C4} note.txt",
	'digits only' => '2026',
];
foreach ($names as $label => $name) {
	$e = entries(headerOf([[7, $name, '/a/files/' . $name]]));
	tally(($e[0]['item'] ?? null) === $name && ($e[0]['ruleName'] ?? null) === $name, 'names with quotes, HTML, accents, an emoji, digits only: unchanged', "$label: " . json_encode($e, JSON_UNESCAPED_UNICODE));
}

// 1 to 4 bytes a character; the cut never splits one
foreach (['x', 'ř', '文', "\u{1F4C4}"] as $char) {
	foreach ([119, 120, 121, 200, 250] as $length) {
		$name = str_repeat($char, $length);
		$value = headerOf([[2147483647, $name, '/a/files/' . $name]]);
		$got = (string)(entries($value)[0]['item'] ?? '');
		$fits = strlen($name) <= ExemptNotes::MAX_NAME_BYTES;
		tally($fits ? $got === $name : strlen($got) <= ExemptNotes::MAX_NAME_BYTES && str_ends_with($got, '…') && str_starts_with($name, substr($got, 0, -strlen('…'))) && strlen($got) > ExemptNotes::MAX_NAME_BYTES - 7,
			'a name longer than 120 bytes is cut between two characters and ends in an ellipsis; a shorter one stays', strlen($char) . " bytes x $length: " . strlen($got));
		tally($value !== '' && strlen($value) <= ExemptNotes::MAX_BYTES, 'one rule always fits into the header', strlen($char) . " bytes x $length: " . strlen($value));
	}
}

$quoted = str_repeat('"', 250); // JSON doubles these
$value = headerOf([[1, $quoted, '/a/files/' . $quoted]]);
check($value !== '' && strlen($value) <= ExemptNotes::MAX_BYTES, 'a rule and a file named with 250 quotes, which JSON doubles: still fits', (string)strlen($value));
$control = str_repeat("\x01", 250); // JSON writes six bytes for each
$value = headerOf([[1, $control, '/a/files/x.txt'], [2, 'Second', '/a/files/x.txt']]);
check(array_column(entries($value) ?? [], 'rule') === [2], 'a rule named with control characters, which JSON makes six times longer, does not fit: left out, the next one is there', (string)json_encode(entries($value)));

$many = [];
for ($i = 1; $i <= 50; $i++) {
	$many[] = [$i, str_repeat('文', 60), '/a/files/' . str_repeat('文', 60)];
}
$value = headerOf($many);
$e = entries($value);
check(strlen($value) <= ExemptNotes::MAX_BYTES && count($e ?? []) >= 2 && array_column($e, 'rule') === range(1, count($e)),
	'50 rules with long names: the first that fit, whole entries only', strlen($value) . ' bytes, ' . count($e ?? []) . ' rules');

$broken = entries(headerOf([[1, "bad \xC5 name", "/a/files/\xFF.txt"]]));
check(count($broken ?? []) === 1 && $broken[0]['rule'] === 1, 'a name that is not UTF-8: still an entry', (string)json_encode($broken));
check(preg_match('~^[A-Za-z0-9+/=]*$~', headerOf([[1, "a\r\nSet-Cookie: x=1", "/a/files/b\r\nX: y"]])) === 1, 'line breaks in names cannot add a header: the value is base64', headerOf([[1, "a\r\nb", "/c\r\nd"]]));

finish();
