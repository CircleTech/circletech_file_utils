<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/hidden_links_test.php
// Checks the hidden links of "Delete with versions and previews" on real files, in a new folder under the system's
// temporary one, which it leaves there: what gets a link, and above all that nothing is overwritten while a file has
// another name.

declare(strict_types=1);

require __DIR__ . '/autoload.php';
require __DIR__ . '/report.php';

use OCA\CircleTechFileUtils\Delete\CannotLink;
use OCA\CircleTechFileUtils\Delete\HiddenLinks;

// as in Nextcloud, whose error handler keeps every message to itself
set_error_handler(static fn (): bool => true);

$windows = PHP_OS_FAMILY === 'Windows';
$work = sys_get_temp_dir() . '/cfu_links_' . bin2hex(random_bytes(6));
mkdir($work, 0700);
$hidden = $work . '/' . HiddenLinks::FOLDER;
$links = new HiddenLinks();
$n = 0;
$file = static function (string $content) use ($work, &$n): string {
	$path = $work . '/file' . $n++;
	file_put_contents($path, $content);
	return $path;
};
$later = static fn (float $seconds = 60): float => hrtime(true) / 1e9 + $seconds;
/** Plans and makes the link; its path. */
$linked = static function (string $path) use ($links, $hidden): string {
	$plan = $links->plan($path, $hidden);
	// no assert(): PHP's production settings leave out the whole call, and the link with it
	$why = is_array($plan) ? $links->make($path, $plan['link'], $plan['inode']) : $plan;
	if ($why !== '') {
		throw new RuntimeException('no link for ' . $path . ': ' . $why);
	}
	return $plan['link'];
};
/** '' or the message of the CannotLink thrown. */
$refused = static function (callable $call): string {
	try {
		$call();
		return '';
	} catch (CannotLink $e) {
		return $e->getMessage();
	}
};

check(str_ends_with(HiddenLinks::FOLDER, '.part'), 'the hidden folder is named so that Nextcloud\'s scans skip it', HiddenLinks::FOLDER);

$secret = str_repeat('secret ', 1000);
$path = $file($secret);
$plan = $links->plan($path, $hidden);
check(is_array($plan) && !$plan['made'] && $plan['inode'] === fileinode($path) && dirname($plan['link']) === $hidden, 'a file can get a link in the hidden folder, which is created', json_encode($plan));
check($links->names($plan['link']) === 0, 'planning makes no link');
check($links->make($path, $plan['link'], $plan['inode']) === '' && $links->names($plan['link']) === 2, 'then the file has one more name', (string)$links->names($plan['link']));
$r = $links->overwrite($plan['link'], 0, $later());
check($r['state'] === HiddenLinks::OTHER_NAME && file_get_contents($path) === $secret && $links->names($plan['link']) === 2, 'while the file has its name, nothing is overwritten', json_encode($r));
$again = $links->plan($path, $hidden);
check(is_array($again) && $again['made'] && $again['link'] === $plan['link'], 'a link an earlier run left is found again', json_encode($again));
check($links->remove($plan['link']) && file_get_contents($path) === $secret && $links->names($path) === 1, 'taking the link off leaves the file as it was');
check($links->remove($plan['link']), 'taking a link off twice is no error');
check($links->overwrite($plan['link'], 0, $later())['state'] === HiddenLinks::GONE, 'a link that is gone is said to be gone');

// the file's name goes, as in Nextcloud's delete; an open handle still sees the bytes after the link is gone
$big = str_repeat('0123456789abcdef', 160 * 1024) . 'tail'; // 2.5 MiB and 4 bytes
foreach (['' => 0, ' from where an earlier call stopped' => 1024 * 1024] as $what => $from) {
	$path = $file($big);
	$link = $linked($path);
	$eye = $windows ? null : fopen($path, 'rb');
	unlink($path);
	$r = $links->overwrite($link, $from, $later());
	check($r === ['state' => HiddenLinks::DONE, 'written' => strlen($big), 'error' => ''] && !file_exists($link), 'the only name left: overwritten' . $what . ', and the link is gone', json_encode($r));
	if ($eye !== null) {
		$now = stream_get_contents($eye);
		fclose($eye);
		$changed = true;
		foreach (str_split(substr($now, $from), 64 * 1024) as $i => $part) {
			$changed = $changed && $part !== substr($big, $from + $i * 64 * 1024, 64 * 1024);
		}
		check(strlen($now) === strlen($big) && substr($now, 0, $from) === substr($big, 0, $from) && $changed, 'every part written holds other bytes, the length is the same' . $what, (string)strlen($now));
	}
}

$path = $file($big);
$link = $linked($path);
unlink($path);
$r = $links->overwrite($link, 0, $later(-1));
check($r === ['state' => HiddenLinks::MORE, 'written' => 0, 'error' => ''] && $links->names($link) === 1, 'no time left: nothing is lost, the link stays', json_encode($r));
$r = $links->overwrite($link, strlen($big) + 5, $later());
check($r['state'] === HiddenLinks::DONE, 'a position past the end starts again', json_encode($r));

$path = $file('');
$link = $linked($path);
unlink($path);
check($links->overwrite($link, 0, $later())['state'] === HiddenLinks::DONE && !file_exists($link), 'an empty file');

$path = $file($secret);
link($path, $path . '_backup');
check($links->plan($path, $hidden) === HiddenLinks::OTHER_NAME, 'a file that has another name on the disk, such as a backup made with hard links, gets no link');

$path = $file($secret);
$plan = $links->plan($path, $hidden);
link($path, $path . '_backup');
check($links->make($path, $plan['link'], $plan['inode']) === HiddenLinks::OTHER_NAME && !file_exists($plan['link']), 'a file that gets another name after the plan gets no link');

// restored from the hidden link's file before the overwrite
$path = $file($secret);
$link = $linked($path);
rename($path, $path . '_restored');
$r = $links->overwrite($link, 0, $later());
check($r['state'] === HiddenLinks::OTHER_NAME && file_get_contents($path . '_restored') === $secret, 'a file moved elsewhere instead of deleted is not overwritten', json_encode($r));

$path = $file($secret);
$plan = $links->plan($path, $hidden);
rename($path, $path . '_old');
file_put_contents($path, 'new');
$why = $refused(static fn () => $links->make($path, $plan['link'], $plan['inode']));
check($why !== '' && !file_exists($plan['link']) && file_get_contents($path) === 'new', 'a file replaced after the plan is refused, and no link stays', $why);

$path = $file($secret);
$link = $linked($path);
unlink($path);
$away = dirname($link) . '-away';
rename(dirname($link), $away);
$r = $links->overwrite($link, 0, $later());
check($links->names($link) === null && !$links->remove($link) && $r['state'] === HiddenLinks::FAILED, 'a hidden folder that is missing does not mean that the link is gone', json_encode($r));
rename($away, dirname($link));
check($links->names($link) === 1 && $links->names($link . '9') === 0 && $links->overwrite($link, 0, $later())['state'] === HiddenLinks::DONE, 'once the folder is back, it is overwritten');

$path = $file($secret);
$link = $linked($path);
unlink($path);
chmod($link, 0444);
$r = $links->overwrite($link, 0, $later());
check((function_exists('posix_geteuid') && posix_geteuid() === 0) || ($r['state'] === HiddenLinks::FAILED && str_contains($r['error'], 'ermission denied') && $links->names($link) === 1), 'a link that cannot be written stays, and the answer says why', json_encode($r));
chmod($link, 0644);
check($links->overwrite($link, 0, $later())['state'] === HiddenLinks::DONE, 'once it can be written it is overwritten');

$path = $file($secret);
chmod($path, 0444);
$plan = $links->plan($path, $hidden);
check($plan === HiddenLinks::NOT_WRITABLE || (function_exists('posix_geteuid') && posix_geteuid() === 0), 'a file the server may not write gets no link', json_encode($plan));

check($refused(static fn () => $links->plan($work . '/none', $hidden)) !== '', 'a file that is not at its place is refused');
file_put_contents($work . '/taken', 'a file');
$why = $refused(static fn () => $links->plan($file($secret), $work . '/taken'));
check(str_contains($why, 'exists'), 'a hidden folder that cannot be made is refused, with the reason', $why);

if (!$windows) {
	$path = $file($secret);
	symlink($path, $path . '_link');
	check($links->plan($path . '_link', $hidden) === HiddenLinks::OTHER_DISK, 'a symbolic link gets no hidden link');
	$other = '/dev/shm/cfu_links_' . bin2hex(random_bytes(6));
	if (is_dir('/dev/shm') && stat('/dev/shm')['dev'] !== stat($work)['dev'] && @file_put_contents($other, $secret) !== false) {
		check($links->plan($other, $hidden) === HiddenLinks::OTHER_DISK, 'a file on another file system than the hidden folder gets no link');
	}
}

finish();
