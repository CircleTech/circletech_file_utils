<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/sandbox_test.php
// Checks how the app reads the stored Sandbox tag (sandbox_tag_id): a whole number from 1 to
// 9223372036854775807 (64-bit: Nextcloud 36 gives its tags long ids) is a tag id, anything else is not valid and marks no
// folder.

declare(strict_types=1);

require __DIR__ . '/autoload.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Sandbox\SandboxTag;

check(SandboxTag::ID_MAX === 9223372036854775807, 'the largest tag id is that of a 64-bit column', (string)SandboxTag::ID_MAX);

// stored text => id
$valid = ['1' => 1, '01' => 1, '7' => 7, '171' => 171, '000171' => 171, '4294967296' => 4294967296,
	'163788706120347648' => 163788706120347648, '9223372036854775807' => 9223372036854775807, '009223372036854775807' => 9223372036854775807];
foreach ($valid as $stored => $id) {
	$stored = (string)$stored;
	tally(SandboxTag::validId($stored) === $id, 'a whole number from 1 to 9223372036854775807, leading zeros too: that id', json_encode($stored) . ' -> ' . json_encode(SandboxTag::validId($stored)));
}

$invalid = ['0', '00', '9223372036854775808', '9999999999999999999', '10000000000000000000', str_repeat('9', 40), '-5', '-0', '+5',
	' 7', '7 ', "7\n", "7\r\n", "1\t7", '', '1,000', '1.5', '7.0', '1e3', '0x10', 'true', 'null', '[]', '٧', '７', 'abc'];
foreach ($invalid as $stored) {
	tally(SandboxTag::validId($stored) === null, 'anything else (0, above 9223372036854775807, a sign, a space, a line break, digits of another script, text): not valid', json_encode($stored) . ' -> ' . json_encode(SandboxTag::validId($stored)));
}

finish();
