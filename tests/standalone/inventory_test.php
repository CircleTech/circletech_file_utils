<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/inventory_test.php
// Checks how the app reads the body of an inventory request (strictly: nothing is cast), and the fingerprints.

declare(strict_types=1);

require __DIR__ . '/autoload.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Inventory\BadInventoryRequest;
use OCA\CircleTechFileUtils\Inventory\Fingerprint;
use OCA\CircleTechFileUtils\Inventory\InventoryRequest;

/** The field a body is refused for; null when it is taken. */
function refusedFor(string $json): ?string {
	try {
		InventoryRequest::parse(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
		return null;
	} catch (BadInventoryRequest $e) {
		return $e->reason;
	}
}

$r = InventoryRequest::parse(json_decode('{"version":1,"parts":["users","teams","groupFolders","rules","sandbox"],"known":{"users":"abc","teams":null},"full":["users"],"sandboxTagId":9223372036854775807}', true));
check($r->parts === ['users', 'teams', 'groupFolders', 'rules', 'sandbox'] && $r->wants('rules') && !$r->wants('trees'), 'the parts asked for', json_encode($r->parts));
check($r->known === ['users' => 'abc'], 'a known fingerprint of null counts as none', json_encode($r->known));
check($r->full === ['users'] && $r->sandboxTagId === PHP_INT_MAX, 'parts in full, and the largest 64-bit tag id', json_encode([$r->full, $r->sandboxTagId]));
$r = InventoryRequest::parse(json_decode('{"version":1,"parts":["trees"],"trees":[{"folderId":9,"known":"f","full":true},{"folderId":7}],"later":1}', true));
check($r->trees === [['folderId' => 9, 'known' => 'f', 'full' => true], ['folderId' => 7, 'known' => null, 'full' => false]], 'the trees in the order given, an unknown key ignored', json_encode($r->trees));

foreach (['{"version":1,"parts":["trees"],"trees":[]}', '{"version":1,"parts":["trees"]}', '{"version":1,"parts":["users"],"known":{},"full":[],"sandboxTagId":null}', '{"version":1,"parts":["users"],"known":{"users":""}}'] as $json) {
	tally(refusedFor($json) === null, 'optional fields left out, null or empty: taken', $json . ' -> ' . json_encode(refusedFor($json)));
}

$bad = [
	'version' => ['{}', '{"version":"1","parts":["users"]}', '{"version":2,"parts":["users"]}', '{"version":1.0,"parts":["users"]}', '{"version":true,"parts":["users"]}'],
	'parts' => ['{"version":1}', '{"version":1,"parts":[]}', '{"version":1,"parts":"users"}', '{"version":1,"parts":["accounts"]}', '{"version":1,"parts":["users","users"]}', '{"version":1,"parts":{"a":"users"}}', '{"version":1,"parts":[1]}'],
	'known' => ['{"version":1,"parts":["users"],"known":"x"}', '{"version":1,"parts":["users"],"known":{"rules":"x"}}', '{"version":1,"parts":["users"],"known":{"users":5}}', '{"version":1,"parts":["users"],"known":["x"]}', '{"version":1,"parts":["users"],"known":{"users":"' . str_repeat('a', 129) . '"}}'],
	'full' => ['{"version":1,"parts":["users"],"full":true}', '{"version":1,"parts":["users"],"full":["trees"]}', '{"version":1,"parts":["users"],"full":["users","users"]}'],
	'sandboxTagId' => ['{"version":1,"parts":["sandbox"],"sandboxTagId":"5"}', '{"version":1,"parts":["sandbox"],"sandboxTagId":0}', '{"version":1,"parts":["sandbox"],"sandboxTagId":-5}', '{"version":1,"parts":["sandbox"],"sandboxTagId":9223372036854775808}', '{"version":1,"parts":["sandbox"],"sandboxTagId":1.5}'],
	'trees' => ['{"version":1,"parts":["trees"],"trees":{"a":1}}', '{"version":1,"parts":["trees"],"trees":[7]}', '{"version":1,"parts":["trees"],"trees":[{}]}', '{"version":1,"parts":["trees"],"trees":[{"folderId":"7"}]}', '{"version":1,"parts":["trees"],"trees":[{"folderId":7,"full":1}]}', '{"version":1,"parts":["trees"],"trees":[{"folderId":7,"known":7}]}', '{"version":1,"parts":["trees"],"trees":[{"folderId":7},{"folderId":7}]}'],
];
foreach ($bad as $reason => $bodies) {
	foreach ($bodies as $json) {
		tally(refusedFor($json) === $reason, 'a wrong type, shape, name or number: refused, with the field as the reason', substr($json, 0, 90) . ' -> ' . json_encode(refusedFor($json)));
	}
}

$a = [['id' => 'a', 'n' => 1], ['id' => 'b', 'n' => 2]];
$f = Fingerprint::of('users', $a);
check(preg_match('/^[0-9a-f]{64}\z/', $f) === 1 && $f === Fingerprint::of('users', $a), 'a fingerprint is 64 hex digits, the same for the same data', $f);
$other = [
	'another part' => Fingerprint::of('teams', $a),
	'an item less' => Fingerprint::of('users', [$a[0]]),
	'a number as text' => Fingerprint::of('users', [['id' => 'a', 'n' => '1'], $a[1]]),
	'null for a value' => Fingerprint::of('users', [['id' => 'a', 'n' => null], $a[1]]),
	'a line break in a value' => Fingerprint::of('users', [['id' => "a\n", 'n' => 1], $a[1]]),
	'no item' => Fingerprint::of('users', []),
];
foreach ($other as $what => $fingerprint) {
	tally($fingerprint !== $f, 'other data: another fingerprint', $what);
}
check(count(array_unique($other)) === count($other), 'each of those differs from the others', (string)count(array_unique($other)));

finish();
