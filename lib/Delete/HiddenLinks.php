<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

/**
 * A second name (a hard link) for a file on the server's disk, in a hidden folder beside it, so that its bytes can
 * still be overwritten after Nextcloud has removed the file's own name. Works on paths on the disk only and knows
 * nothing of Nextcloud.
 *
 * Bytes are overwritten only while the hidden link is the only name left (the link count of the open file is 1): as
 * long as anything else names them, they may be a file somebody needs.
 */
class HiddenLinks {
	/** ends in ".part", so that Nextcloud's file scans skip it (NC:lib/private/Files/Cache/Scanner.php, isPartialFile) */
	public const FOLDER = 'circletech_file_utils_delete.part';

	/** why a file gets no link, so that it can only be deleted */
	public const OTHER_NAME = 'other-name';
	public const OTHER_DISK = 'other-disk';
	public const NO_LINKS = 'no-hard-links';
	public const NOT_WRITABLE = 'not-writable';

	/** what overwrite() answers */
	public const DONE = 'done';
	public const MORE = 'more';
	public const FAILED = 'failed';
	public const GONE = 'gone';

	private const CHUNK = 1024 * 1024;
	/** bytes written between two waits for the disk, so that the time limit holds */
	private const SYNC_EVERY = 64 * 1024 * 1024;

	/** @var array<string, bool> hidden folder => whether its file system makes hard links */
	private array $tried = [];
	/** the message of the last call that failed */
	private string $error = '';

	/**
	 * Whether the file can get a link in the hidden folder, which is created when it is missing.
	 *
	 * @return array{link: string, inode: int, made: bool}|string the link's path, the file's inode, and whether an
	 *                                                           earlier run has made the link already; or why not
	 * @throws CannotLink when that could not be found out: nothing has happened to the file
	 */
	public function plan(string $path, string $folder): array|string {
		clearstatcache();
		$stat = $this->quietly(static fn () => stat($path));
		if ($stat === false) {
			throw new CannotLink('no file at its place: ' . $this->error);
		}
		if (is_link($path)) {
			return self::OTHER_DISK;
		}
		if (!is_dir($folder) && !$this->quietly(static fn () => mkdir($folder, 0700)) && !is_dir($folder)) {
			throw new CannotLink('cannot create the hidden folder: ' . $this->error);
		}
		$there = $this->quietly(static fn () => stat($folder));
		if ($there === false) {
			throw new CannotLink('cannot read the hidden folder: ' . $this->error);
		}
		if ($there['dev'] !== $stat['dev']) {
			return self::OTHER_DISK;
		}
		// the inode is enough: every link of a folder is on one file system, and a link keeps its inode in use
		$link = $folder . '/' . $stat['ino'];
		$old = $this->quietly(static fn () => stat($link));
		if ($old !== false && $old['ino'] !== $stat['ino']) {
			throw new CannotLink('another file has the name of the hidden link');
		}
		if ($stat['nlink'] > ($old === false ? 1 : 2)) {
			return self::OTHER_NAME;
		}
		$handle = $this->quietly(static fn () => fopen($path, 'r+b'));
		if ($handle === false) {
			return self::NOT_WRITABLE;
		}
		fclose($handle);
		if ($old === false && !$this->makesLinks($folder)) {
			return self::NO_LINKS;
		}
		return ['link' => $link, 'inode' => $stat['ino'], 'made' => $old !== false];
	}

	/**
	 * Makes the link that plan() described.
	 *
	 * @return string '' when it is there; otherwise why the file can only be deleted
	 * @throws CannotLink when it failed and may work another time, or when another file is at the path now
	 */
	public function make(string $path, string $link, int $inode): string {
		if (!$this->quietly(static fn () => link($path, $link))) {
			if (stripos($this->error, 'cross-device') !== false) {
				// one file system mounted twice: the device number does not tell
				return self::OTHER_DISK;
			}
			throw new CannotLink('cannot make the hidden link: ' . $this->error);
		}
		clearstatcache();
		$stat = $this->quietly(static fn () => stat($link));
		if ($stat === false || $stat['ino'] !== $inode) {
			$this->remove($link);
			throw new CannotLink('the file was replaced', true);
		}
		if ($stat['nlink'] !== 2) {
			$this->remove($link);
			return $stat['nlink'] > 2 ? self::OTHER_NAME : self::NO_LINKS;
		}
		return '';
	}

	/** Gives the link's file its name back, at the same place as before. */
	public function putBack(string $link, string $path): bool {
		return $this->quietly(static fn () => link($link, $path));
	}

	/**
	 * How many names the link's file has, the link among them; 0 when the link is gone; null when that cannot be told:
	 * the hidden folder is missing or cannot be read, such as on a disk that is not mounted at the moment.
	 */
	public function names(string $link): ?int {
		clearstatcache();
		$stat = $this->quietly(static fn () => stat($link));
		if ($stat !== false) {
			return $stat['nlink'];
		}
		$error = $this->error;
		// a failed stat() does not say why; the folder's list tells a link that is gone from one that cannot be read
		$list = $this->quietly(static fn () => scandir(dirname($link)));
		$this->error = $error;
		return $list === false || in_array(basename($link), $list, true) ? null : 0;
	}

	/**
	 * Writes random bytes over the whole file and waits until the disk has them, then removes the link; nothing of that
	 * while the file has another name.
	 *
	 * @param int $from how many bytes an earlier call has written
	 * @param float $deadline as hrtime(true) / 1e9: after it, the call stops, and a later one goes on
	 * @return array{state: string, written: int, error: string} DONE, MORE, FAILED, GONE (no such link) or OTHER_NAME
	 */
	public function overwrite(string $link, int $from, float $deadline): array {
		$names = $this->names($link);
		if ($names === null) {
			return ['state' => self::FAILED, 'written' => $from, 'error' => $this->error];
		}
		if ($names === 0) {
			return ['state' => self::GONE, 'written' => $from, 'error' => ''];
		}
		$handle = $this->quietly(static fn () => fopen($link, 'r+b'));
		if ($handle === false) {
			return ['state' => self::FAILED, 'written' => $from, 'error' => $this->error];
		}
		$at = $from;
		try {
			// asked of the open file: what is written below goes into this very file, whatever happens to its names
			$stat = fstat($handle);
			if ($stat === false) {
				return ['state' => self::FAILED, 'written' => $from, 'error' => $this->error];
			}
			if ($stat['nlink'] !== 1) {
				return ['state' => self::OTHER_NAME, 'written' => $from, 'error' => ''];
			}
			$size = $stat['size'];
			if ($at < 0 || $at > $size) {
				$at = 0;
			}
			if (fseek($handle, $at) !== 0) {
				return ['state' => self::FAILED, 'written' => $from, 'error' => $this->error];
			}
			$synced = $at;
			while ($at < $size) {
				$late = hrtime(true) / 1e9 >= $deadline;
				if ($late || $at - $synced >= self::SYNC_EVERY) {
					if (!$this->quietly(static fn () => fflush($handle) && fsync($handle))) {
						return ['state' => self::FAILED, 'written' => $synced, 'error' => $this->error];
					}
					$synced = $at;
				}
				if ($late) {
					return ['state' => self::MORE, 'written' => $at, 'error' => ''];
				}
				$length = max(1, min(self::CHUNK, $size - $at));
				if ($this->quietly(static fn () => fwrite($handle, random_bytes($length))) !== $length) {
					return ['state' => self::FAILED, 'written' => $synced, 'error' => $this->error];
				}
				$at += $length;
			}
			if (!$this->quietly(static fn () => fflush($handle) && fsync($handle))) {
				return ['state' => self::FAILED, 'written' => $synced, 'error' => $this->error];
			}
		} finally {
			fclose($handle);
		}
		return $this->remove($link)
			? ['state' => self::DONE, 'written' => $at, 'error' => '']
			: ['state' => self::FAILED, 'written' => $at, 'error' => $this->error];
	}

	/** Removes the link only; the file stays under its other names. True when the link is gone. */
	public function remove(string $link): bool {
		if ($this->quietly(static fn () => unlink($link))) {
			return true;
		}
		$error = $this->error;
		$gone = $this->names($link) === 0;
		$this->error = $error;
		return $gone;
	}

	/** Tries it with an empty file of its own. */
	private function makesLinks(string $folder): bool {
		if (!isset($this->tried[$folder])) {
			if (!function_exists('link')) {
				return $this->tried[$folder] = false;
			}
			$probe = $folder . '/try-' . bin2hex(random_bytes(8));
			if ($this->quietly(static fn () => file_put_contents($probe, '')) === false) {
				throw new CannotLink('cannot write into the hidden folder: ' . $this->error);
			}
			$second = $probe . '-2';
			$this->tried[$folder] = $this->quietly(static fn () => link($probe, $second)) && $this->names($second) === 2;
			$this->remove($second);
			$this->remove($probe);
		}
		return $this->tried[$folder];
	}

	/**
	 * Runs a call that answers false when it fails, and keeps PHP's message. Through a handler of its own:
	 * Nextcloud's error handler leaves nothing for error_get_last().
	 */
	private function quietly(callable $call): mixed {
		$this->error = 'no reason given';
		set_error_handler(function (int $level, string $message): bool {
			$this->error = $message;
			return true;
		});
		try {
			return $call();
		} finally {
			restore_error_handler();
		}
	}
}
