<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

/**
 * What the server says of the file systems under a folder: where an overwrite of a file's bytes goes. Linux only, from
 * /proc/self/mountinfo and /sys; in a container or a virtual machine this describes the virtual disk. Nothing here
 * proves what a disk keeps. Whatever cannot be read is null, never an error.
 */
class DiskFacts {
	/** File systems that write changed data to a new place and keep the old one until they reuse it. */
	private const COPY_ON_WRITE = ['btrfs', 'zfs', 'bcachefs'];
	/** File systems whose data is kept by another machine, or by the host of a virtual one. */
	private const REMOTE = ['nfs', 'nfs4', 'cifs', 'smb3', 'smbfs', 'ceph', 'glusterfs', 'lustre', '9p', 'virtiofs', 'vboxsf',
		'fuse.glusterfs', 'fuse.sshfs', 'fuse.ceph', 'fuse.rclone', 'fuse.s3fs'];
	/** At most this many file systems are listed; a server may mount one for each user. */
	public const PLACES_MAX = 20;

	public function __construct(
		private string $mountInfo = '/proc/self/mountinfo',
		private string $sys = '/sys',
	) {
	}

	/**
	 * The file system that holds a folder, then those mounted below it.
	 *
	 * @return array{places: list<array{path: string, fileSystem: ?string, kind: ?string, rotating: ?bool}>, more: int}
	 */
	public function below(string $folder): array {
		$real = @realpath($folder);
		$folder = $real === false ? rtrim($folder, '/') : $real;
		// silenced: open_basedir may forbid the folder
		$text = @is_readable($this->mountInfo) ? @file_get_contents($this->mountInfo) : false;
		$mounts = self::parse($text === false ? '' : $text);
		$holding = null;
		$below = [];
		foreach ($mounts as $mount) {
			if (self::within($folder, $mount['path'])) {
				// the deepest one; of two on the same folder, the later covers the earlier
				if ($holding === null || strlen($mount['path']) >= strlen($holding['path'])) {
					$holding = $mount;
				}
			} elseif (self::within($mount['path'], $folder)) {
				$below[$mount['path']] = $mount;
			}
		}
		ksort($below, SORT_STRING);
		$places = [$this->place($folder, $holding)];
		foreach (array_slice($below, 0, self::PLACES_MAX - 1) as $path => $mount) {
			$places[] = $this->place((string)$path, $mount);
		}
		return ['places' => $places, 'more' => max(0, count($below) - (self::PLACES_MAX - 1))];
	}

	/**
	 * The mounts of a mountinfo text (proc(5)).
	 *
	 * @return list<array{path: string, device: string, fileSystem: string, source: string}>
	 */
	public static function parse(string $text): array {
		$mounts = [];
		foreach (explode("\n", $text) as $line) {
			// optional fields stand between the sixth field and a lone "-"
			$halves = explode(' - ', $line, 2);
			$left = explode(' ', $halves[0]);
			$right = explode(' ', $halves[1] ?? '');
			if (count($left) < 6 || count($right) < 2 || preg_match('/^\d+:\d+$/D', $left[2]) !== 1) {
				continue;
			}
			$mounts[] = ['path' => self::unescape($left[4]), 'device' => $left[2], 'fileSystem' => $right[0], 'source' => self::unescape($right[1])];
		}
		return $mounts;
	}

	/** A space, tab, line break and backslash stand as three octal digits in mountinfo. */
	private static function unescape(string $field): string {
		return preg_replace_callback('/\\\\([0-7]{3})/', static fn (array $m): string => chr((int)octdec($m[1]) & 0xff), $field) ?? $field;
	}

	private static function within(string $path, string $folder): bool {
		return $folder === '/' || $path === $folder || str_starts_with($path, $folder . '/');
	}

	/**
	 * @param array{path: string, device: string, fileSystem: string, source: string}|null $mount
	 * @return array{path: string, fileSystem: ?string, kind: ?string, rotating: ?bool}
	 */
	private function place(string $path, ?array $mount): array {
		$type = $mount['fileSystem'] ?? null;
		return [
			'path' => $path,
			'fileSystem' => $type,
			'kind' => match (true) {
				in_array($type, self::COPY_ON_WRITE, true) => 'copy_on_write',
				in_array($type, self::REMOTE, true) => 'remote',
				default => null,
			},
			'rotating' => $mount === null ? null : $this->rotating($mount['device'], $mount['source']),
		];
	}

	/** Whether the disk of a device says that it rotates; null when it says nothing. */
	private function rotating(string $device, string $source): ?bool {
		$folders = [$this->sys . '/dev/block/' . $device];
		// btrfs gives a device number of its own; the disk it is on is named as the source
		if (str_starts_with($source, '/dev/')) {
			$real = @realpath($source);
			$name = basename($real === false ? $source : $real);
			if (preg_match('/^[A-Za-z0-9._!-]+$/D', $name) === 1 && trim($name, '.') !== '') {
				$folders[] = $this->sys . '/class/block/' . $name;
			}
		}
		foreach ($folders as $folder) {
			// a partition has no queue of its own, its disk has
			foreach (['/queue/rotational', '/../queue/rotational'] as $file) {
				$text = @is_readable($folder . $file) ? @file_get_contents($folder . $file) : false;
				if ($text !== false && in_array(trim($text), ['0', '1'], true)) {
					return trim($text) === '1';
				}
			}
		}
		return null;
	}
}
