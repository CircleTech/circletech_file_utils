<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/l10n_test.php
//
// Checks every translation in l10n/ against the template, translationfiles/templates/circletech_file_utils.pot:
// - l10n/<lang>.json and l10n/<lang>.js hold the same translations and plural form, and what
//   translationfiles/<lang>/circletech_file_utils.po holds (a correction belongs in the .po; the l10n files are
//   generated from it);
// - every string of the template is translated (en_GB excepted: the English is British), and nothing else is;
// - a translation keeps the placeholders (%s, %1$s, %d, %n, {name}) and the product names of its English; the
//   app's name may be the language's own ("CircleTech" and the rest translated), the same in every string;
// - a plural has as many forms as its language's plural form says, each with %n, except a form that says its count
//   as a word ("Un fichier"), which is right only where one count alone reaches the form: that needs Nextcloud's
//   plural rules to check;
// - no translation is empty, holds a "|" (Nextcloud then shows an error text instead, NC 35
//   lib/private/L10N/L10NString.php), a "%" that is no placeholder (vsprintf() there throws) or a U+FFFD
//   replacement character.

declare(strict_types=1);

set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
	throw new ErrorException($message, 0, $level, $file, $line);
});

// every check of a kind is one tallied result, with the language in the message, so that a new language adds no names
require __DIR__ . '/report.php';

const APP_ID = 'circletech_file_utils';
const APP_NAME = 'CircleTech File Utils';
const NAMES = [APP_NAME, 'CryptoCult', 'Nextcloud'];
$root = dirname(__DIR__, 2);

/** @return array<string, array{plural: ?string, str: list<string>}> by msgid, from a gettext .pot or .po file */
function readPo(string $path): array {
	$out = [];
	$id = $plural = null;
	$str = [];
	$field = null;
	$unquote = static fn (string $s): string => preg_replace_callback('/\\\\(.)/', static fn ($m) => match ($m[1]) {
		'n' => "\n", 't' => "\t", default => $m[1],
	}, $s);
	$flush = static function () use (&$out, &$id, &$plural, &$str, &$field): void {
		if ($id !== null && $id !== '') {
			ksort($str);
			$out[$id] = ['plural' => $plural, 'str' => array_values($str)];
		}
		$id = $plural = $field = null;
		$str = [];
	};
	foreach (preg_split('/\r\n|\n|\r/', file_get_contents($path)) as $line) {
		if (str_starts_with($line, '#~')) {
			$flush(); // obsolete entries: strings no longer in the template
			continue;
		}
		if (preg_match('/^msgid "(.*)"$/', $line, $m)) {
			$flush();
			$id = $unquote($m[1]);
			$field = 'id';
		} elseif (preg_match('/^msgid_plural "(.*)"$/', $line, $m)) {
			$plural = $unquote($m[1]);
			$field = 'plural';
		} elseif (preg_match('/^msgstr(?:\[(\d+)\])? "(.*)"$/', $line, $m)) {
			$field = (int)($m[1] === '' ? 0 : $m[1]);
			$str[$field] = $unquote($m[2]);
		} elseif (preg_match('/^"(.*)"$/', $line, $m)) {
			if ($field === 'id') {
				$id .= $unquote($m[1]);
			} elseif ($field === 'plural') {
				$plural .= $unquote($m[1]);
			} elseif (is_int($field)) {
				$str[$field] .= $unquote($m[1]);
			}
		}
	}
	$flush();
	return $out;
}

/** @return list<string> placeholders and product names, sorted */
function marks(string $text): array {
	preg_match_all('/%(?:\d+\$)?[sdn]|\{[a-zA-Z_]+\}|' . implode('|', array_map('preg_quote', NAMES)) . '/', $text, $m);
	sort($m[0]);
	return $m[0];
}

$template = array_map(static fn ($e) => $e['plural'], readPo("$root/translationfiles/templates/" . APP_ID . '.pot'));
check(count($template) > 0, 'the template has strings');
$appInfo = [];
foreach (simplexml_load_file("$root/appinfo/info.xml") as $node) {
	if (in_array($node->getName(), ['name', 'summary', 'description'], true) && in_array((string)($node['lang'] ?? 'en'), ['', 'en'], true)) {
		$appInfo[] = trim((string)$node);
	}
}

$langs = 0;
foreach (glob("$root/l10n/*.json") as $jsonPath) {
	$lang = basename($jsonPath, '.json');
	$langs++;
	$json = json_decode(file_get_contents($jsonPath), true);
	tally(is_array($json['translations'] ?? null) && is_string($json['pluralForm'] ?? null), 'every <lang>.json holds translations and pluralForm', "$lang.json");
	if (!is_array($json['translations'] ?? null)) {
		continue;
	}
	$t = $json['translations'];
	// the app's name: "CircleTech" and the rest translated; in the checks below it counts as the English name
	$localName = is_string($t[APP_NAME] ?? null) ? $t[APP_NAME] : APP_NAME;
	tally(str_starts_with($localName, 'CircleTech'), "the app's name starts with CircleTech in every language", "$lang: $localName");
	tally(preg_match('/nplurals\s*=\s*(\d+)/', (string)$json['pluralForm'], $m) === 1, 'every <lang>.json gives nplurals', "$lang.json");
	$nplurals = (int)($m[1] ?? 0);

	$js = file_get_contents("$root/l10n/$lang.js");
	$ok = preg_match('/^OC\.L10N\.register\(\s*"' . APP_ID . '",\s*(\{.*\}),\s*("(?:[^"\\\\]|\\\\.)*")\);\s*$/s', $js, $jm) === 1;
	tally($ok && json_decode($jm[1], true) === $t && json_decode($jm[2]) === $json['pluralForm'], 'every <lang>.js matches its <lang>.json', "$lang.js");

	$poPath = "$root/translationfiles/$lang/" . APP_ID . '.po';
	$po = is_file($poPath) ? readPo($poPath) : [];
	tally($lang === 'en_GB' || $po !== [], 'translationfiles/<lang> holds the .po of every language', "$lang");
	foreach ($po as $id => $e) {
		if ($e['str'] === [] || in_array('', $e['str'], true)) {
			continue;
		}
		$key = $e['plural'] === null ? $id : "_{$id}_::_{$e['plural']}_";
		if (array_key_exists($key, $t)) {
			tally(($e['plural'] === null ? [$t[$key]] : $t[$key]) === $e['str'], 'every l10n/<lang>.json holds what its .po holds', "$lang: $id");
		}
	}

	foreach ($template as $id => $plural) {
		$key = $plural === null ? $id : "_{$id}_::_{$plural}_";
		if (!array_key_exists($key, $t)) {
			// en_GB is the English; the App Store's texts are in info.xml
			tally($lang === 'en_GB' || in_array($id, $appInfo, true), 'every string of the template is translated', "$lang: $id");
			continue;
		}
		$forms = $plural === null ? [$t[$key]] : $t[$key];
		if ($plural !== null) {
			tally(is_array($forms) && count($forms) === $nplurals, "a plural has its language's number of forms", "$lang ($nplurals forms): $id");
		} else {
			tally(is_string($t[$key]), 'a string without a plural is one text', "$lang: $id");
		}
		foreach ((array)$forms as $i => $form) {
			$english = $plural === null || $i === 0 ? $id : $plural;
			$form = (string)$form;
			tally($form !== '' && !str_contains($form, '|') && !str_contains($form, "\u{FFFD}")
				&& preg_match('/%(?!(?:\d+\$)?[sdn])/', $form) !== 1, 'no translation is empty or holds "|", a stray "%" or U+FFFD', "$lang: $form");
			$expected = $plural !== null && !str_contains($form, '%n') ? str_replace('%n', '', $english) : $english;
			tally(marks(str_replace($localName, APP_NAME, $form)) === marks($expected), 'a translation keeps the placeholders and names of its English',
				"$lang: $form\n  en: $english");
		}
	}
	foreach (array_keys($t) as $key) {
		$id = preg_match('/^_(.*)_::_(.*)_$/s', $key, $km) ? $km[1] : $key;
		tally(array_key_exists($id, $template), 'nothing is translated that the template lacks', "$lang: $key");
	}
}
check($langs > 0, 'l10n/ holds translations', "$langs languages, " . count($template) . ' strings');

finish();
