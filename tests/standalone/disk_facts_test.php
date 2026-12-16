<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/disk_facts_test.php
// Checks what the app tells of the file systems under a folder, from made-up copies of /proc/self/mountinfo and /sys in
// a new folder under the system's temporary one, which it leaves there. Nothing readable is "unknown", never an error.

declare(strict_types=1);

require __DIR__ . '/autoload.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Delete\DiskFacts;

// Windows allows no folder named as a device number (8:0): there the disks found by number stay unknown
$numbered = PHP_OS_FAMILY !== 'Windows';
$work = sys_get_temp_dir() . '/cfu_disk_' . bin2hex(random_bytes(6));
mkdir($work . '/sys/dev/block', 0700, true);
$n = 0;
/** The facts of a folder that does not exist here, for this mountinfo. */
$facts = static function (string $mountInfo, string $folder) use ($work, &$n): array {
	$file = $work . '/mountinfo' . $n++;
	file_put_contents($file, $mountInfo);
	return (new DiskFacts($file, $work . '/sys'))->below($folder);
};
/** A disk of the made-up /sys: what its queue says of rotation. */
$disk = static function (string $folder, string $rotational) use ($work, $numbered): void {
	if (!$numbered && str_contains($folder, ':')) {
		return;
	}
	mkdir($work . '/sys/' . $folder . '/queue', 0700, true);
	file_put_contents($work . '/sys/' . $folder . '/queue/rotational', $rotational . "\n");
};
$disk('dev/block/8:0', '1');
$disk('dev/block/259:0', '0');
$disk('dev/block/7:7', 'what');
$disk('class/block/vdb', '0');

$root = "20 1 8:0 / / rw,relatime - ext4 /dev/sda rw\n";
$r = $facts($root, '/cfu/data');
check($r === ['places' => [['path' => '/cfu/data', 'fileSystem' => 'ext4', 'kind' => null, 'rotating' => $numbered ? true : null]], 'more' => 0], 'a folder on the root file system', json_encode($r));

$r = $facts($root . "21 20 259:0 /x /cfu/data rw shared:1 master:2 - xfs /dev/nvme0n1 rw\n22 20 8:0 / /cfu/data2 rw - ext3 /dev/sda rw\n", '/cfu/data/');
check($r['places'] === [['path' => '/cfu/data', 'fileSystem' => 'xfs', 'kind' => null, 'rotating' => $numbered ? false : null]], 'a mount of its own, with optional fields; a folder whose name only begins the same is no part of it', json_encode($r));

$r = $facts($root . "21 20 259:0 / /cfu/data rw - xfs /dev/nvme0n1 rw\n23 21 0:50 / /cfu/data rw - tmpfs tmpfs rw\n", '/cfu/data');
check($r['places'][0]['fileSystem'] === 'tmpfs' && $r['places'][0]['rotating'] === null, 'of two mounts on one folder, the later one', json_encode($r));

$r = $facts($root . "24 20 0:40 / /cfu/data/__groupfolders rw - nfs4 nas:/export rw\n25 20 0:41 / /cfu/data/bob\\040b rw - btrfs /dev/vdb rw\n", '/cfu/data');
check(array_column($r['places'], 'path') === ['/cfu/data', '/cfu/data/__groupfolders', '/cfu/data/bob b'], 'the mounts below it, with a space in a name', json_encode($r));
check($r['places'][1] === ['path' => '/cfu/data/__groupfolders', 'fileSystem' => 'nfs4', 'kind' => 'remote', 'rotating' => null], 'a network file system: another machine, rotation unknown', json_encode($r['places'][1]));
check($r['places'][2]['kind'] === 'copy_on_write' && $r['places'][2]['rotating'] === false, 'btrfs: copy-on-write, its disk found by its name', json_encode($r['places'][2]));

if ($numbered) {
	// a partition: /sys/dev/block/8:17 is a link into its disk's folder, which has the queue
	$disk('devices/sdb', '0');
	mkdir($work . '/sys/devices/sdb/sdb1', 0700);
	symlink($work . '/sys/devices/sdb/sdb1', $work . '/sys/dev/block/8:17');
	$r = $facts("20 1 8:17 / / rw - ext4 /dev/sdb1 rw\n", '/cfu/data');
	check($r['places'][0]['rotating'] === false, 'a partition: what its disk says', json_encode($r));
}

$many = $root;
for ($i = 0; $i < 30; $i++) {
	$many .= sprintf("%d 20 8:0 / /cfu/data/u%02d rw - ext4 /dev/sda rw\n", 100 + $i, $i);
}
$r = $facts($many, '/cfu/data');
check(count($r['places']) === DiskFacts::PLACES_MAX && $r['more'] === 31 - DiskFacts::PLACES_MAX, 'many mounts: cut short, the rest counted', count($r['places']) . ' + ' . $r['more']);

$unknown = ['places' => [['path' => '/cfu/data', 'fileSystem' => null, 'kind' => null, 'rotating' => null]], 'more' => 0];
foreach (['', "no mountinfo at all\n", "20 1 x:y / / rw - ext4 /dev/sda rw\n", "20 1 8:0 / / rw ext4 /dev/sda rw\n"] as $text) {
	tally($facts($text, '/cfu/data') === $unknown, 'a mountinfo that says nothing: unknown', json_encode($text) . ' -> ' . json_encode($facts($text, '/cfu/data')));
}
$r = (new DiskFacts($work . '/none', $work . '/none'))->below('/cfu/data');
check($r === $unknown, 'no mountinfo: unknown', json_encode($r));
$r = $facts("20 1 7:7 / / rw - ext4 /dev/../../etc rw\n", '/cfu/data');
check($r['places'][0]['rotating'] === null, 'a disk that says neither 0 nor 1: unknown', json_encode($r));

finish();
