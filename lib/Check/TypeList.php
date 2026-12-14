<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * The file-type part of a folder rule: what the folder accepts or refuses. The rest of a rule (its name, tag and
 * mode) lives with the stored rule; this part is all Judge needs.
 */
final class TypeList {
	public const ALLOW = 'allow';
	public const DENY = 'deny';

	/**
	 * Office and LibreOffice lock files, Word's temporary files, the folder files of macOS and Windows, and the
	 * "._" companion files macOS writes on drives that cannot hold its metadata.
	 */
	public const DEFAULT_ALWAYS_ALLOWED = ['~$*', '.~lock.*#', '~*.tmp', '._*', '.DS_Store', 'Thumbs.db', 'desktop.ini'];

	/** The kind of CryptoCult containers in FileKinds, and their extension. */
	public const CONTAINER_KIND = 'cedc';

	/** What lets a file that is not a container into a list that accepts only containers (strictGap()). */
	public const GAP_NAMES_ONLY = 'names_only';
	public const GAP_MORE_ALWAYS_ALLOWED = 'more_always_allowed';

	/** @var list<string> */
	public readonly array $kinds;
	/** @var list<string> lowercase, without the dot */
	public readonly array $extensions;
	/** @var list<string> */
	public readonly array $alwaysAllowed;

	/**
	 * @param list<string> $kinds kinds from FileKinds, checked by content
	 * @param list<string> $extensions further extensions, judged by name only
	 * @param bool $contentCheck false: every kind is judged by name only too
	 * @param bool $refuseCannotTell what happens when the content cannot be confirmed either way
	 * @param list<string> $alwaysAllowed name patterns (* and ?) an allow list lets through, see Judge
	 */
	public function __construct(
		public readonly string $list,
		array $kinds,
		array $extensions = [],
		public readonly bool $contentCheck = true,
		public readonly bool $refuseCannotTell = false,
		array $alwaysAllowed = self::DEFAULT_ALWAYS_ALLOWED,
	) {
		if ($list !== self::ALLOW && $list !== self::DENY) {
			throw new \InvalidArgumentException('list must be allow or deny');
		}
		foreach ($kinds as $kind) {
			if (!FileKinds::exists($kind)) {
				throw new \InvalidArgumentException('unknown file kind');
			}
		}
		$this->kinds = array_values(array_unique($kinds));
		$this->extensions = array_values(array_filter(array_unique(array_map(
			static fn (string $e): string => strtolower(trim(ltrim(trim($e), '.'))),
			$extensions,
		)), static fn (string $e): bool => $e !== ''));
		$this->alwaysAllowed = array_values(array_filter($alwaysAllowed, static fn (string $p): bool => $p !== ''));
	}

	/**
	 * The always-allowed patterns $name matches, case ignored.
	 *
	 * @return list<string>
	 */
	public function alwaysAllowedPatterns(string $name): array {
		$slash = strrpos($name, '/');
		if ($slash !== false) {
			$name = substr($name, $slash + 1);
		}
		$matching = [];
		foreach ($this->alwaysAllowed as $pattern) {
			$regex = '/\A' . strtr(preg_quote($pattern, '/'), ['\*' => '.*', '\?' => '.']) . '\z/is';
			if (preg_match($regex, $name) === 1) {
				$matching[] = $pattern;
			}
		}
		return $matching;
	}

	public function isAlwaysAllowed(string $name): bool {
		return $this->alwaysAllowedPatterns($name) !== [];
	}

	/** An allow list of CryptoCult containers alone: the kind "cedc", and no extension but "cedc". */
	public function containersOnly(): bool {
		return $this->list === self::ALLOW
			&& $this->kinds === [self::CONTAINER_KIND]
			&& array_diff($this->extensions, [self::CONTAINER_KIND]) === [];
	}

	/**
	 * For a list that accepts only containers, what lets a file that is not one in (a GAP_*); null for its strict form,
	 * which lets in only the default lock and temporary files besides containers. Judge decides so: with the content
	 * check off a name alone passes; an always-allowed pattern with its own ending admits a file of no known type up to
	 * 1 MiB, so a pattern beyond the default list ("*.txt") admits plain files. Patterns are compared as written: one
	 * that differs from the default only in capitals counts as more. A rule that lets files the check cannot decide on
	 * through (and reports them) stays in the strict form (user, 2026-12-14, twice: Kraken's rule does so and earns the
	 * CryptoCult mark): then a .cedc that starts like a ZIP whose directory cannot be read, undecided content of any size
	 * under an always-allowed name, and an unreadable file pass too, as docs/folder-rules.md says.
	 */
	public function strictGap(): ?string {
		if (!$this->contentCheck) {
			return self::GAP_NAMES_ONLY;
		}
		if (array_diff($this->alwaysAllowed, self::DEFAULT_ALWAYS_ALLOWED) !== []) {
			return self::GAP_MORE_ALWAYS_ALLOWED;
		}
		return null;
	}
}
