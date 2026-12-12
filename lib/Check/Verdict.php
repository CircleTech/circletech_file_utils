<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/** Judge's answer for one file name, and for its content when it was checked. */
final class Verdict {
	/** the name decides and lets the file through: an extension judged by name only, or no content check */
	public const PASS_NAME = 'pass-name';
	/** the name passes, and the content must be checked before the file is let through */
	public const CHECK_CONTENT = 'check-content';
	/** the content was checked and fits the rule */
	public const PASS_CONTENT = 'pass-content';
	/** an empty file, which passes on its name */
	public const PASS_EMPTY = 'pass-empty';
	/** a name on the always-allowed list of an allow list, whose content is none of the checked kinds */
	public const PASS_ALWAYS_ALLOWED = 'pass-always-allowed';
	/** allow list: the extension is not on it; deny list: it is */
	public const REFUSE_NAME = 'refuse-name';
	/** allow list: the content is of no listed kind; deny list: the content is a refused kind */
	public const REFUSE_CONTENT = 'refuse-content';
	/** an always-allowed name on unrecognised content larger than such helper files are */
	public const REFUSE_SIZE = 'refuse-size';
	/** the content could not be confirmed either way; $allowed follows the rule's setting */
	public const CANNOT_TELL = 'cannot-tell';

	public function __construct(
		public readonly bool $allowed,
		public readonly string $code,
		/** the kind the name claims, if any */
		public readonly ?string $nameKind = null,
		/** what the content was found to be, when it was checked */
		public readonly ?Detection $detection = null,
	) {
	}
}
