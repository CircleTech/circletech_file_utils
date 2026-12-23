<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

/**
 * A hash of a list of items: equal fingerprints mean equal data. The caller gives the items in an order that does not
 * depend on the database, with their keys in a fixed order.
 */
final class Fingerprint {
	/** Raise it when the meaning of a field changes while its value may stay the same. */
	private const FORMAT = 1;

	/**
	 * @param iterable<array<string, mixed>> $items
	 * @throws \JsonException a value that cannot be written as JSON, which could not be sent either
	 */
	public static function of(string $part, iterable $items): string {
		$hash = hash_init('sha256');
		hash_update($hash, self::FORMAT . ' ' . $part . "\n");
		foreach ($items as $item) {
			// JSON escapes line breaks, so a line is one item
			hash_update($hash, json_encode($item, JSON_THROW_ON_ERROR) . "\n");
		}
		return hash_final($hash);
	}
}
