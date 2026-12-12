<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// The result lines of the tests, for people and for a program that collects them:
// - one line per check: "ok" or "FAIL", the check's name and a message, separated by tabs. The name is the same in
//   every run (printable ASCII, at most 150 characters, unique when case is ignored); what the run found goes into
//   the message, where a backslash, tab, CR and LF are written as \\, \t, \r and \n;
// - other lines are remarks;
// - the last line: "END", a tab, and the counts. A run without it stopped early.
// The exit code is the number of failed checks, at most 125.

declare(strict_types=1);

final class Report {
	/** the failed parts of a tallied check that its message shows, each cut to PART characters */
	private const SHOWN = 20;
	private const PART = 300;
	/** the failed parts of a tallied check printed as remarks, whole */
	private const REMARKS = 1000;

	public static int $checks = 0;
	public static int $failed = 0;
	/** @var array<string, true> */
	private static array $names = [];
	private static int $bad = 0;
	/** @var array<string, array{0: int, 1: int, 2: list<string>}> name => [parts, failed parts, the first failed parts' messages] */
	private static array $tallies = [];

	public static function line(bool $ok, string $name, string $message): void {
		$problem = self::nameProblem($name);
		if ($problem !== null) {
			$message = "the name \"$name\": $problem; the check " . ($ok ? 'passed' : 'failed') . "; $message";
			$name = 'bad check name ' . ++self::$bad;
			$ok = false;
		}
		self::$names[strtolower($name)] = true;
		self::$checks++;
		if (!$ok) {
			self::$failed++;
		}
		echo ($ok ? 'ok' : 'FAIL'), "\t", $name, "\t", strtr($message, ['\\' => '\\\\', "\t" => '\t', "\r" => '\r', "\n" => '\n']), "\n";
	}

	public static function tally(bool $ok, string $name, string $message): void {
		self::$tallies[$name] ??= [0, 0, []];
		self::$tallies[$name][0]++;
		if ($ok) {
			return;
		}
		$failed = ++self::$tallies[$name][1];
		if ($failed <= self::SHOWN) {
			self::$tallies[$name][2][] = mb_strlen($message, 'UTF-8') > self::PART ? mb_substr($message, 0, self::PART, 'UTF-8') . '...' : $message;
		}
		// every failed part is also printed at once, whole, as a remark (up to REMARKS of them), so that the message's
		// first ones do not hide the others and a run that stops before finish() still shows what failed
		if ($failed <= self::REMARKS) {
			echo 'failed part of ', $name, ': ', strtr($message, ["\r" => ' ', "\n" => ' ']), "\n";
		} elseif ($failed === self::REMARKS + 1) {
			echo 'failed part of ', $name, ': more than ', self::REMARKS, " failed parts, the rest not printed\n";
		}
	}

	public static function finish(): never {
		$checks = static fn (int $n): string => $n === 1 ? '1 check' : "$n checks";
		foreach (self::$tallies as $name => [$parts, $failed, $shown]) {
			self::line($failed === 0, (string)$name, $failed === 0
				? $checks($parts)
				: "$failed of " . $checks($parts) . ' failed' . ($failed > count($shown) ? ', the first ' . count($shown) : '') . ":\n" . implode("\n", $shown));
		}
		echo "END\t", self::$checks, ' checks, ', self::$failed, " failed, 0 sections skipped\n";
		exit(min(self::$failed, 125));
	}

	private static function nameProblem(string $name): ?string {
		if ($name === '') {
			return 'empty';
		}
		if (strlen($name) > 150) {
			return 'longer than 150 characters';
		}
		if (preg_match('/[^\x20-\x7e]/', $name) === 1) {
			return 'not printable ASCII';
		}
		if ($name[0] === ' ' || $name[strlen($name) - 1] === ' ') {
			return 'a space at an end';
		}
		return isset(self::$names[strtolower($name)]) ? 'used before' : null;
	}
}

/** One check, printed at once. */
function check(bool $ok, string $name, string $message = ''): void {
	Report::line($ok, $name, $message);
}

/** A part of the check $name, which finish() prints once: passed when every part passed, else with the first 20
 * failed parts' messages. Every failed part is also printed at once, as a remark (the first 1000). A check whose
 * parts never ran is not printed, so a name of a part made only under a condition comes and goes with that
 * condition's data. */
function tally(bool $ok, string $name, string $message = ''): void {
	Report::tally($ok, $name, $message);
}

/** The tallied checks, the completion line, and the exit. */
function finish(): never {
	Report::finish();
}
