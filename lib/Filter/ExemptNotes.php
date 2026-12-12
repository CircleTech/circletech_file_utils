<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

/**
 * What this request wrote only because its account is exempt from a rule, told to the page that sent the request in a
 * header of the answer (js/exempt.js shows it). Nothing is kept on the server.
 *
 * The header holds base64 of a JSON list with one entry per rule: the rule's id and name, the first item's name, the
 * number of items, and a key that is the same when the same items are written again. It stays small: a web server may
 * take only 4 KB of headers from PHP, and turn a larger answer into an error although the write succeeded.
 */
class ExemptNotes {
	public const HEADER = 'X-CFU-Exempt';
	public const MAX_BYTES = 1024;
	public const MAX_NAME_BYTES = 120;

	/** @var array<int, array{name: string, paths: array<string, true>}> by rule id */
	private array $byRule = [];

	/** @param string $path the file or folder written, as reports name it; its last part is shown */
	public function add(int $ruleId, string $ruleName, string $path): void {
		if (isset($this->byRule[$ruleId]['paths'][$path])) {
			return; // the WebDAV plugin and the storage wrapper see the same write
		}
		$this->byRule[$ruleId]['name'] = $ruleName;
		$this->byRule[$ruleId]['paths'][$path] = true;
		$value = $this->value();
		if ($value !== '' && !headers_sent()) {
			header(self::HEADER . ': ' . $value);
		}
	}

	/** The header's value, at most MAX_BYTES long: a rule that no longer fits is left out. */
	public function value(): string {
		$entries = [];
		$value = '';
		foreach ($this->byRule as $ruleId => $rule) {
			$paths = array_map('strval', array_keys($rule['paths']));
			$entries[] = [
				'rule' => $ruleId,
				'ruleName' => self::cut($rule['name']),
				'item' => self::cut(substr($paths[0], (int)strrpos('/' . $paths[0], '/'))),
				'count' => count($paths),
				'key' => hash('xxh32', implode("\0", $paths)),
			];
			$next = base64_encode((string)json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
			if (strlen($next) > self::MAX_BYTES) {
				array_pop($entries);
				continue;
			}
			$value = $next;
		}
		return $value;
	}

	/** A name of at most MAX_NAME_BYTES bytes, cut between two characters. */
	private static function cut(string $name): string {
		return strlen($name) <= self::MAX_NAME_BYTES ? $name : mb_strcut($name, 0, self::MAX_NAME_BYTES - strlen('…'), 'UTF-8') . '…';
	}
}
