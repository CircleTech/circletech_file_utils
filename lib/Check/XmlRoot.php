<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * The root element of an XML (or HTML) text, found by a small scanner instead of an XML parser.
 *
 * The scanner skips a byte-order mark, the declaration, processing instructions, comments and a DOCTYPE (with its
 * internal subset, by bracket matching), then reads the root element's name and its namespace declarations.
 * It keeps the DOCTYPE's name (an HTML page says "html" there even when what follows is not XML) and whether the
 * text began with an XML declaration.
 *
 * Nothing is fetched and nothing is expanded but one thing: a namespace written as a reference to an entity of the
 * internal subset ('xmlns="&ns_svg;"', as older Illustrator versions write) takes that entity's literal value, one
 * level deep. External entities and nested references stay unresolved, so entity tricks have no effect.
 */
final class XmlRoot {
	public const SCAN_BYTES = 65536;

	public const FOUND = 'found';
	/** the text does not start like XML or HTML */
	public const NOT_XML = 'not-xml';
	/** the scanned bytes ended before the root element */
	public const INCOMPLETE = 'incomplete';

	private function __construct(
		public readonly string $status,
		public readonly string $localName = '',
		public readonly string $namespace = '',
		/** the DOCTYPE's name, lowercase; '' without a DOCTYPE */
		public readonly string $doctypeName = '',
		/** the text began with an XML declaration ("<?xml ...?>") */
		public readonly bool $xmlDeclaration = false,
	) {
	}

	public static function scan(string $bytes): self {
		$text = self::toUtf8(substr($bytes, 0, self::SCAN_BYTES));
		if ($text === null) {
			return new self(self::NOT_XML);
		}
		$n = strlen($text);
		$p = 0;
		$doctype = '';
		$entities = [];
		$declaration = preg_match('/\A\s*<\?xml\s/', $text) === 1;
		// by reference: the DOCTYPE's name is found after this is made
		$stop = static function (string $status) use (&$doctype, $declaration): self {
			return new self($status, '', '', $doctype, $declaration);
		};
		while (true) {
			$p += strspn($text, " \t\r\n", $p);
			if ($p >= $n) {
				return $stop($p === 0 ? self::NOT_XML : self::INCOMPLETE);
			}
			if ($text[$p] !== '<') {
				return $stop(self::NOT_XML);
			}
			if (substr_compare($text, '<?', $p, 2) === 0) {
				$q = strpos($text, '?>', $p + 2);
				if ($q === false) {
					return $stop(self::INCOMPLETE);
				}
				$p = $q + 2;
				continue;
			}
			if (substr_compare($text, '<!--', $p, 4) === 0) {
				$q = strpos($text, '-->', $p + 4);
				if ($q === false) {
					return $stop(self::INCOMPLETE);
				}
				$p = $q + 3;
				continue;
			}
			if ($p + 9 <= $n && strncasecmp(substr($text, $p, 9), '<!DOCTYPE', 9) === 0) {
				if (preg_match('/\G\s+([A-Za-z_:\x80-\xFF][A-Za-z0-9._:\-\x80-\xFF]*)/', $text, $d, 0, $p + 9) === 1) {
					$doctype = strtolower($d[1]);
				}
				$q = self::skipDoctype($text, $p + 9);
				if ($q === null) {
					return $stop(self::INCOMPLETE);
				}
				$entities = self::internalEntities(substr($text, $p, $q - $p));
				$p = $q;
				continue;
			}
			break;
		}
		if (preg_match('/\G<([A-Za-z_\x80-\xFF][A-Za-z0-9._\-\x80-\xFF]*)(?::([A-Za-z_\x80-\xFF][A-Za-z0-9._\-\x80-\xFF]*))?/', $text, $m, 0, $p) !== 1) {
			return $stop(self::NOT_XML);
		}
		$prefix = isset($m[2]) ? $m[1] : '';
		$local = isset($m[2]) ? $m[2] : $m[1];
		$p += strlen($m[0]);
		$namespaces = [];
		while (preg_match('/\G\s+([A-Za-z_:\x80-\xFF][A-Za-z0-9._:\-\x80-\xFF]*)\s*=\s*("[^"]*"|\'[^\']*\')/', $text, $a, 0, $p) === 1) {
			$p += strlen($a[0]);
			$attr = $a[1];
			if ($attr === 'xmlns' || str_starts_with($attr, 'xmlns:')) {
				$namespaces[$attr === 'xmlns' ? '' : substr($attr, 6)] = self::resolve(substr($a[2], 1, -1), $entities);
			}
		}
		return new self(self::FOUND, $local, $namespaces[$prefix] ?? '', $doctype, $declaration);
	}

	/**
	 * The general entities a DOCTYPE's internal subset declares with a literal value.
	 *
	 * @return array<string, string>
	 */
	private static function internalEntities(string $doctype): array {
		$entities = [];
		if (preg_match_all('/<!ENTITY\s+([A-Za-z_:][A-Za-z0-9._:\-]*)\s+(?:"([^"]*)"|\'([^\']*)\')\s*>/', $doctype, $all, PREG_SET_ORDER) > 0) {
			foreach ($all as $e) {
				$entities[$e[1]] ??= ($e[2] ?? '') !== '' ? $e[2] : ($e[3] ?? '');
			}
		}
		return $entities;
	}

	/**
	 * An attribute value with its entity and character references replaced, one level deep.
	 *
	 * @param array<string, string> $entities
	 */
	private static function resolve(string $value, array $entities): string {
		if (!str_contains($value, '&')) {
			return $value;
		}
		$predefined = ['lt' => '<', 'gt' => '>', 'amp' => '&', 'apos' => "'", 'quot' => '"'];
		return (string)preg_replace_callback('/&([A-Za-z_:][A-Za-z0-9._:\-]*);/', static function (array $m) use ($entities, $predefined): string {
			return $predefined[$m[1]] ?? $entities[$m[1]] ?? $m[0];
		}, $value);
	}

	/** The position after the DOCTYPE's closing ">", or null when it does not close within the text. */
	private static function skipDoctype(string $text, int $p): ?int {
		$n = strlen($text);
		$depth = 0;
		while ($p < $n) {
			$p += strcspn($text, "\"'[]<>", $p);
			if ($p >= $n) {
				return null;
			}
			$c = $text[$p];
			if ($c === '"' || $c === "'") {
				$q = strpos($text, $c, $p + 1);
				if ($q === false) {
					return null;
				}
				$p = $q + 1;
			} elseif ($c === '<') {
				if (substr_compare($text, '<!--', $p, 4) === 0) {
					$q = strpos($text, '-->', $p + 4);
					if ($q === false) {
						return null;
					}
					$p = $q + 3;
				} elseif (substr_compare($text, '<?', $p, 2) === 0) {
					// a processing instruction may hold brackets and quotes of its own
					$q = strpos($text, '?>', $p + 2);
					if ($q === false) {
						return null;
					}
					$p = $q + 2;
				} else {
					$p++;
				}
			} elseif ($c === '[') {
				$depth++;
				$p++;
			} elseif ($c === ']') {
				$depth--;
				$p++;
			} else { // '>'
				$p++;
				if ($depth <= 0) {
					return $p;
				}
			}
		}
		return null;
	}

	/** The text as UTF-8, after the byte-order mark; null for binary data that cannot be XML. */
	private static function toUtf8(string $bytes): ?string {
		if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
			return substr($bytes, 3);
		}
		$from = null;
		if (str_starts_with($bytes, "\xFF\xFE")) {
			[$from, $bytes] = ['UTF-16LE', substr($bytes, 2)];
		} elseif (str_starts_with($bytes, "\xFE\xFF")) {
			[$from, $bytes] = ['UTF-16BE', substr($bytes, 2)];
		} elseif (preg_match('/\A(?:[ \t\r\n]\0)*<\0/', $bytes) === 1) {
			$from = 'UTF-16LE';
		} elseif (preg_match('/\A(?:\0[ \t\r\n])*\0</', $bytes) === 1) {
			$from = 'UTF-16BE';
		}
		if ($from === null) {
			return $bytes;
		}
		$bytes = substr($bytes, 0, strlen($bytes) & ~1);
		$text = mb_convert_encoding($bytes, 'UTF-8', $from);
		return is_string($text) ? $text : null;
	}
}
