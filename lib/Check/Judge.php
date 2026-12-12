<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * Decides whether one file fits one rule's type list.
 *
 * Allow list:
 * - the name's extension must belong to a listed kind, or be a listed extension, or the name must match an
 *   always-allowed pattern; a listed extension that belongs to a known kind is checked as that kind;
 * - for a listed kind, the content must be one that a listed kind accepts (a .zip may hold a docx, and a JPEG
 *   named .png passes where both are listed);
 * - an always-allowed name: a pattern that ends in "*" ("~$*") still needs an extension the list accepts by name;
 *   the content passes when a listed kind accepts it, or when it is unrecognised and at most
 *   ALWAYS_ALLOWED_MAX_BYTES (a lock file is a few hundred bytes); a program named "~$x.docx" is refused.
 *
 * Deny list:
 * - the name's extension must not belong to a listed kind or be a listed extension;
 * - the content's most specific kind must not be listed: a ban on zip does not catch a docx. A ban on a kind also
 *   catches its variants (FileKinds::deniedBy). A protected Office file is judged as the kind its name gives.
 *
 * Both: an empty file passes on its name; "cannot tell" follows the rule's setting.
 */
final class Judge {
	public const ALWAYS_ALLOWED_MAX_BYTES = 1024 * 1024;

	/** The decision by name alone, before the content exists. */
	public static function byName(TypeList $list, string $name): Verdict {
		$nameKind = FileKinds::kindOfName($name);
		$ext = FileKinds::extension($name);
		if ($list->list === TypeList::DENY) {
			if (($nameKind !== null && in_array($nameKind, self::denied($list), true)) || in_array($ext, $list->extensions, true)) {
				return new Verdict(false, Verdict::REFUSE_NAME, $nameKind);
			}
			if ($list->contentCheck && $list->kinds !== []) {
				return new Verdict(true, Verdict::CHECK_CONTENT, $nameKind);
			}
			return new Verdict(true, Verdict::PASS_NAME, $nameKind);
		}
		if (self::claimedKind($list, $name) !== null) {
			return new Verdict(true, $list->contentCheck ? Verdict::CHECK_CONTENT : Verdict::PASS_NAME, $nameKind);
		}
		if ($ext !== '' && in_array($ext, $list->extensions, true)) {
			return new Verdict(true, Verdict::PASS_NAME, $nameKind);
		}
		// the extension is not accepted: only a pattern with its own fixed ending ("~*.tmp", "Thumbs.db") lets it in
		foreach ($list->alwaysAllowedPatterns($name) as $pattern) {
			if (!str_ends_with($pattern, '*')) {
				return new Verdict(true, $list->contentCheck ? Verdict::CHECK_CONTENT : Verdict::PASS_ALWAYS_ALLOWED, $nameKind);
			}
		}
		return new Verdict(false, Verdict::REFUSE_NAME, $nameKind);
	}

	/** The whole decision, the name first, then the content as $detection describes it. */
	public static function byContent(TypeList $list, string $name, Detection $detection): Verdict {
		$byName = self::byName($list, $name);
		if ($byName->code !== Verdict::CHECK_CONTENT) {
			return $byName;
		}
		$nameKind = $byName->nameKind;
		if ($detection->kind === FileKinds::EMPTY) {
			return new Verdict(true, Verdict::PASS_EMPTY, $nameKind, $detection);
		}
		return $list->list === TypeList::DENY
			? self::denyContent($list, $nameKind, $detection)
			: self::allowContent($list, $name, $nameKind, $detection);
	}

	private static function denyContent(TypeList $list, ?string $nameKind, Detection $detection): Verdict {
		$candidates = $detection->candidates;
		if ($detection->kind === 'office-protected' && $nameKind !== null && in_array($nameKind, $candidates, true)) {
			$candidates = [$nameKind]; // protected, so its type is not readable: "budget.xlsx" is a workbook
		}
		if (array_intersect($candidates, self::denied($list)) === []) {
			return new Verdict(true, Verdict::PASS_CONTENT, $nameKind, $detection);
		}
		return $detection->certain
			? new Verdict(false, Verdict::REFUSE_CONTENT, $nameKind, $detection)
			: self::cannotTell($list, $nameKind, $detection);
	}

	private static function allowContent(TypeList $list, string $name, ?string $nameKind, Detection $detection): Verdict {
		$accepted = self::accepted($list, self::claimedKind($list, $name));
		if ($detection->certain) {
			if (in_array($detection->kind, $accepted, true)) {
				return new Verdict(true, Verdict::PASS_CONTENT, $nameKind, $detection);
			}
			if ($list->isAlwaysAllowed($name) && !self::recognised($detection)) {
				// a lock file or a folder file: small, and of no type the app knows
				return ($detection->size === null || $detection->size <= self::ALWAYS_ALLOWED_MAX_BYTES)
					? new Verdict(true, Verdict::PASS_ALWAYS_ALLOWED, $nameKind, $detection)
					: new Verdict(false, Verdict::REFUSE_SIZE, $nameKind, $detection);
			}
			return new Verdict(false, Verdict::REFUSE_CONTENT, $nameKind, $detection);
		}
		if (array_intersect($detection->candidates, $accepted) !== [] || $list->isAlwaysAllowed($name)) {
			return self::cannotTell($list, $nameKind, $detection);
		}
		return new Verdict(false, Verdict::REFUSE_CONTENT, $nameKind, $detection);
	}

	/** The kind the name claims when the allow list takes it by that kind (listed, or its extension listed). */
	private static function claimedKind(TypeList $list, string $name): ?string {
		$nameKind = FileKinds::kindOfName($name);
		if ($nameKind === null) {
			return null;
		}
		return (in_array($nameKind, $list->kinds, true) || in_array(FileKinds::extension($name), $list->extensions, true)) ? $nameKind : null;
	}

	/** @return list<string> the detected kinds an allow list takes */
	private static function accepted(TypeList $list, ?string $claimedKind): array {
		$accepted = $claimedKind !== null ? FileKinds::accepts($claimedKind) : [];
		foreach ($list->kinds as $kind) {
			$accepted = [...$accepted, ...FileKinds::accepts($kind)];
		}
		return array_values(array_unique($accepted));
	}

	/** @return list<string> the detected kinds a deny list refuses */
	private static function denied(TypeList $list): array {
		$denied = [];
		foreach ($list->kinds as $kind) {
			$denied = [...$denied, ...FileKinds::deniedBy($kind)];
		}
		return array_values(array_unique($denied));
	}

	/** Content of a kind the app knows; lock files and folder files are unknown, Thumbs.db is "another OLE2 file". */
	private static function recognised(Detection $detection): bool {
		return $detection->kind !== FileKinds::UNKNOWN && $detection->kind !== 'ole-other';
	}

	private static function cannotTell(TypeList $list, ?string $nameKind, Detection $detection): Verdict {
		return new Verdict(!$list->refuseCannotTell, Verdict::CANNOT_TELL, $nameKind, $detection);
	}
}
