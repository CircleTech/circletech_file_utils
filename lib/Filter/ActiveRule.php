<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use OCA\CircleTechFileUtils\Check\FileKinds;
use OCA\CircleTechFileUtils\Check\TypeList;
use OCA\CircleTechFileUtils\Db\Rule;

/** A rule as the filter applies it, rebuilt from the cached rule list. */
final class ActiveRule {
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly bool $enforced,
		public readonly TypeList $types,
		/** @var list<string> the user ids whose writes the rule does not judge while they are administrators */
		public readonly array $exemptAccounts = [],
		/** the restricted system tag that puts the rule on folders; 0 when not known */
		public readonly int $tagId = 0,
	) {
	}

	/** @param array<string, mixed> $data Rule::jsonSerialize() */
	public static function fromArray(array $data): ?self {
		try {
			$kinds = array_values(array_filter((array)($data['kinds'] ?? []), static fn ($k): bool => is_string($k) && FileKinds::exists($k)));
			return new self(
				(int)$data['id'],
				(string)$data['name'],
				($data['mode'] ?? '') === Rule::MODE_ENFORCE,
				new TypeList((string)$data['list'], $kinds, (array)($data['extensions'] ?? []), (bool)$data['contentCheck'], (bool)$data['refuseCannotTell'], (array)($data['alwaysAllowed'] ?? [])),
				array_values(array_filter((array)($data['exemptAccounts'] ?? []), 'is_string')),
				(int)($data['tagId'] ?? 0),
			);
		} catch (\InvalidArgumentException) {
			return null;
		}
	}
}
