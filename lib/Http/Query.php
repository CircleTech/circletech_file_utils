<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Http;

use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\IL10N;

/**
 * Query parameters taken as the client sent them and checked here. Nextcloud's dispatcher casts a parameter typed
 * `int` with settype(), so an empty or misspelt number would silently become 0, and a missing or array-valued
 * `string` gets a 400 without an OCS body. Controllers type such parameters `mixed` and pass them through this.
 */
final class Query {
	/** @throws OCSBadRequestException */
	public static function text(mixed $value, string $name, IL10N $l): string {
		if (!is_string($value) || $value === '') {
			throw new OCSBadRequestException($l->t('The parameter "%s" is missing.', [$name]));
		}
		return $value;
	}

	/**
	 * A path in the user's files; empty means the user's root folder.
	 *
	 * @throws OCSBadRequestException
	 */
	public static function path(mixed $value, IL10N $l): string {
		if (!is_string($value)) {
			throw new OCSBadRequestException($l->t('The parameter "%s" is missing.', ['path']));
		}
		return $value;
	}

	/**
	 * A whole number of 0 or more, or null when the parameter is absent or empty.
	 *
	 * @throws OCSBadRequestException
	 */
	public static function count(mixed $value, string $name, IL10N $l): ?int {
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_string($value) || preg_match('/^\d{1,18}\z/', $value) !== 1) {
			throw new OCSBadRequestException($l->t('The parameter "%s" must be a whole number of 0 or more.', [$name]));
		}
		return (int)$value;
	}

	/**
	 * Comma-separated whole numbers, at most $max of them, or null when the parameter is absent or empty.
	 *
	 * @return list<int>|null
	 * @throws OCSBadRequestException
	 */
	public static function idList(mixed $value, string $name, int $max, IL10N $l): ?array {
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_string($value) || preg_match('/^\d{1,18}(,\d{1,18})*\z/', $value) !== 1) {
			throw new OCSBadRequestException($l->t('The parameter "%s" must be file ids separated by commas.', [$name]));
		}
		$ids = array_values(array_unique(array_map('intval', explode(',', $value))));
		if (count($ids) > $max) {
			throw new OCSBadRequestException($l->t('The parameter "%1$s" holds more than %2$d ids.', [$name, $max]));
		}
		return $ids;
	}
}
