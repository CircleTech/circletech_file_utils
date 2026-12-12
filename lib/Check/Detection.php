<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Check;

/**
 * What a file's content is, as far as the checks can tell.
 *
 * - certain: $kind is a kind from FileKinds::KINDS or FileKinds::DETECTED_ONLY, or "unknown" (no signature
 *   matched) or "empty".
 * - not certain ("cannot tell"): the file looks like one of $candidates but could not be confirmed, e.g. a ZIP
 *   without its directory, a PDF without its end marker, or a read error.
 *
 * $size is the file's size in bytes when the classifier knew it (always, from Classifier::classify()).
 */
final class Detection {
	public const CANNOT_TELL = 'cannot-tell';

	/** @param list<string> $candidates */
	private function __construct(
		public readonly string $kind,
		public readonly bool $certain,
		public readonly array $candidates,
		public readonly string $note,
		public readonly ?int $size = null,
	) {
	}

	public function withSize(int $size): self {
		return new self($this->kind, $this->certain, $this->candidates, $this->note, $size);
	}

	public static function of(string $kind, string $note = ''): self {
		return new self($kind, true, FileKinds::candidatesOf($kind), $note);
	}

	public static function unknown(): self {
		return new self(FileKinds::UNKNOWN, true, [], '');
	}

	public static function empty(): self {
		return new self(FileKinds::EMPTY, true, [], '', 0);
	}

	/** @param list<string> $candidates */
	public static function cannotTell(array $candidates, string $note): self {
		return new self(self::CANNOT_TELL, false, array_values($candidates), $note);
	}

	public function __toString(): string {
		if ($this->certain) {
			return $this->kind . ($this->note !== '' ? " ({$this->note})" : '');
		}
		return 'cannot tell: ' . $this->note . ' [' . implode(', ', $this->candidates) . ']';
	}
}
