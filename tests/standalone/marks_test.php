<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/marks_test.php
// Checks which mark a folder rule gives its folders in Files: the CryptoCult mark only for a rule that refuses files,
// accepts only CryptoCult containers, checks the content and always accepts no more than the default lock and temporary
// files (its strict form); the filter for any other rule that refuses files; none for a rule that only reports, is
// switched off, or whose tag is no longer restricted.

declare(strict_types=1);

require __DIR__ . '/autoload.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Check\TypeList;
use OCA\CircleTechFileUtils\Filter\FolderMarks;

/** A list as a rule stores it; the strict containers-only form unless an argument says otherwise. */
function containers(array $extensions = [], bool $content = true, bool $cannotTell = true, array $always = TypeList::DEFAULT_ALWAYS_ALLOWED, string $list = TypeList::ALLOW, array $kinds = ['cedc']): TypeList {
	return new TypeList($list, $kinds, $extensions, $content, $cannotTell, $always);
}

function mark(TypeList $types, bool $enabled = true, bool $enforced = true, bool $restricted = true): string {
	$m = FolderMarks::forRule($enabled, $enforced, $types, $restricted);
	return ($m['mark'] ?? '-') . '/' . ($m['why'] ?? '-');
}

$cases = [
	// the strict form, also with the extension "cedc" ticked and with fewer always-allowed patterns
	['the strict form: the CryptoCult mark', containers(), 'containers/-'],
	['the extension cedc as well', containers(['cedc']), 'containers/-'],
	['the extension written .CEDC', containers(['.CEDC']), 'containers/-'],
	['fewer always-allowed patterns', containers([], true, true, ['~$*', 'Thumbs.db']), 'containers/-'],
	['no always-allowed pattern', containers([], true, true, []), 'containers/-'],
	// containers only, but something else gets in: the filter, and why
	['content check off: a renamed plain file passes', containers([], false), 'types/names_only'],
	['content check off and undecided let through: the first gap', containers([], false, false), 'types/names_only'],
	['a file the check cannot decide on let through and reported, as in Kraken\'s rule', containers([], true, false), 'containers/-'],
	['an always-allowed pattern beyond the default (*.txt)', containers([], true, true, array_merge(TypeList::DEFAULT_ALWAYS_ALLOWED, ['*.txt'])), 'types/more_always_allowed'],
	['a default pattern in other capitals counts as more', containers([], true, true, ['thumbs.db']), 'types/more_always_allowed'],
	// not containers only: the filter, no reason
	['another extension besides cedc', containers(['txt']), 'types/-'],
	['another kind besides cedc', containers([], true, true, TypeList::DEFAULT_ALWAYS_ALLOWED, TypeList::ALLOW, ['cedc', 'pdf']), 'types/-'],
	['a deny list of containers', containers([], true, true, TypeList::DEFAULT_ALWAYS_ALLOWED, TypeList::DENY), 'types/-'],
	['an allow list without containers', containers([], true, true, TypeList::DEFAULT_ALWAYS_ALLOWED, TypeList::ALLOW, ['pdf']), 'types/-'],
	['an allow list of the extension cedc alone, no kind', containers(['cedc'], true, true, TypeList::DEFAULT_ALWAYS_ALLOWED, TypeList::ALLOW, []), 'types/-'],
];
foreach ($cases as [$name, $types, $expected]) {
	$got = mark($types);
	tally($got === $expected, 'a rule that refuses files: the mark its list gives, and why', $name . ': ' . $expected . ' expected, got ' . $got);
}

// no mark at all, whatever the list: the first reason wins
$strict = containers();
foreach ([
	['switched off', mark($strict, false), 'off'],
	['switched off and only reporting', mark($strict, false, false), 'off'],
	['only reports', mark($strict, true, false), 'report'],
	['only reports, its tag not restricted', mark($strict, true, false, false), 'report'],
	['its tag users may assign', mark($strict, true, true, false), 'tag'],
	['another list, its tag users may assign', mark(containers(['txt']), true, true, false), 'tag'],
] as [$name, $got, $why]) {
	tally($got === '-/' . $why, 'no mark, and the first reason why', $name . ': -/' . $why . ' expected, got ' . $got);
}

check(containers()->containersOnly() && !containers(['pdf'])->containersOnly(), 'containersOnly(): the kind cedc and no other extension', '');
check(containers()->strictGap() === null, 'strictGap(): null for the strict form', '');

finish();
