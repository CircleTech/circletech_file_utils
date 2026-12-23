<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/inventory_tree_test.php
// Checks how the trees of the inventory are walked, over folders made up here: a folder that cannot be listed, the depth,
// the number of items and the memory, over one tree and several. Not the 25 seconds, which would make it slow.

declare(strict_types=1);

namespace OCP\Files {
	interface Node { public function getId(); public function getName(); public function getPath(); }
	interface Folder extends Node { public function isReadable(); public function getDirectoryListing(); }
	interface IRootFolder { public function getUserFolder($uid); }
	class NotFoundException extends \Exception {}
	class NotPermittedException extends \Exception {}
	class DavUtil { public static function getDavPermissions($a, $b): string { return 'RGDNVCK'; } }
}
namespace OCP\Files\Mount { interface IMountManager {} interface IMountPoint {} }
namespace OCP\App { interface IAppManager {} }
namespace OCP { interface IURLGenerator { public function getWebroot(); } }

namespace {
	require __DIR__ . '/autoload.php';
	require __DIR__ . '/report.php';

	use OCA\CircleTechFileUtils\Inventory\FailureLog;
	use OCA\CircleTechFileUtils\Inventory\GroupFoldersReader;
	use OCA\CircleTechFileUtils\Inventory\TreeReader;
	use OCP\Files\Folder;
	use OCP\Files\Node;

	class MadeUpFile implements Node {
		private static int $next = 100;
		private int $id;
		public function __construct(public string $path) { $this->id = self::$next++; }
		public function getId() { return $this->id; }
		public function getName() { return basename($this->path); }
		public function getPath() { return $this->path; }
		public function getMimetype() { return 'text/plain'; }
		public function getEtag() { return 'e' . $this->id; }
		public function getSize() { return 1; }
		public function getOwner() { return null; }
		public function getMTime() { return 1; }
		public function getCreationTime() { return 0; }
	}
	class MadeUpFolder extends MadeUpFile implements Folder {
		/** @var list<MadeUpFile> */
		public array $holds = [];
		public bool $readable = true;
		public bool $throws = false;
		public function isReadable() { return $this->readable; }
		public function isCreatable() { return true; }
		public function getParent() { return $this; }
		public function getDirectoryListing() {
			if ($this->throws) { throw new \RuntimeException('storage'); }
			// in another order than by id, as a database may give them
			return array_reverse($this->holds);
		}
		public function folder(string $name): self { return $this->holds[] = new self($this->path . '/' . $name); }
		public function file(string $name): void { $this->holds[] = new MadeUpFile($this->path . '/' . $name); }
		public function files(int $n): void { for ($i = 0; $i < $n; $i++) { $this->file('f' . $i); } }
	}
	class MadeUpRoots extends GroupFoldersReader {
		/** @var array<int, MadeUpFolder|\Exception> */
		public array $roots = [];
		public function __construct() {}
		public function root(string $userId, int $folderId): ?Folder {
			$root = $this->roots[$folderId] ?? null;
			return $root instanceof \Exception ? throw $root : $root;
		}
	}
	class NoLog extends FailureLog {
		/** @var list<string> */
		public array $noted = [];
		public function __construct() {}
		public function note(string $what, \Throwable $e, string $why = ''): void { $this->noted[] = $what; }
	}

	// 50,000 made-up files need more than PHP's default limit
	ini_set('memory_limit', '-1');
	$home = new MadeUpFolder('/admin/files');
	$rootFolder = new class($home) implements OCP\Files\IRootFolder { public function __construct(private $home) {} public function getUserFolder($uid) { return $this->home; } };
	$url = new class implements OCP\IURLGenerator { public function getWebroot() { return '/cloud'; } };
	$roots = new MadeUpRoots();
	$log = new NoLog();
	$reader = new TreeReader($roots, $rootFolder, $url, $log);
	/** @return list<array<string, mixed>> the answer for trees given as [id, known, full] or an id */
	$ask = static fn (array $trees): array => $reader->read('admin', array_map(static fn ($t): array => ['folderId' => ((array)$t)[0], 'known' => ((array)$t)[1] ?? null, 'full' => ((array)$t)[2] ?? false], $trees));
	/** each tree in a few words */
	$brief = static fn (array $out): string => implode(', ', array_map(static fn (array $t): string => $t['folderId'] . ' ' . (isset($t['deferred']) ? 'deferred' : (isset($t['reachable']) ? 'not reachable'
		: ($t['reason'] ?? (($t['unchanged'] ?? false) ? 'unchanged' : 'complete')) . (isset($t['items']) ? ' ' . count($t['items']) : ''))), $out));
	$names = static fn (array $t): string => implode(' ', array_column($t['items'] ?? [], 'name'));

	$a = $roots->roots[1] = $home->folder('A');
	$a->file('top');
	$p = $a->folder('P');
	$p->file('p1');
	$q = $p->folder('Q');
	$q->file('q1');
	$qq = $q->folder('QQ');
	$qq->file('deep');
	$shut = $p->folder('Shut');
	$shut->file('hidden');
	$a->folder('Next')->file('n1');
	$t = $ask([1])[0];
	$known = $t['fingerprint'];
	check($names($t) === 'A top P p1 Q q1 QQ deep Shut hidden Next n1', 'parents before what they hold, siblings by file id', $names($t));
	check($t['items'][2]['path'] === '/cloud/remote.php/dav/files/admin/A/P/' && $t['items'][2]['folderCount'] === 2 && $t['items'][2]['fileCount'] === 1, 'the address with the server\'s own path, and the counts', json_encode($t['items'][2]));
	check($brief($ask([[1, $known]])) === '1 unchanged' && $brief($ask([[1, $known, true]])) === '1 complete 12', 'known: unchanged; known and asked for in full: the items', $brief($ask([[1, $known, true]])));
	foreach (['readable' => false, 'throws' => true] as $field => $value) {
		$before = $shut->$field;
		$shut->$field = $value;
		$t = $ask([[1, $known]])[0];
		tally($names($t) === 'A top P Next n1' && $t['reason'] === 'unreadable' && $t['unread'] === ['/cloud/remote.php/dav/files/admin/A/P/'] && !isset($t['fingerprint']),
			'a listed folder that cannot be read or listed: its parent is unread, what the parent holds left out', $field . ': ' . json_encode($t['unread']) . ' ' . $names($t));
		$shut->$field = $before;
	}
	$qq->readable = $shut->readable = false;
	$t = $ask([1])[0];
	check($t['unread'] === ['/cloud/remote.php/dav/files/admin/A/P/'], 'an unread folder inside an unread one is not named', json_encode($t['unread']));
	$qq->readable = $shut->readable = true;
	$a->folder('Closed')->readable = false;
	$t = $ask([1])[0];
	check($t['items'] === [] && $t['unread'] === ['/cloud/remote.php/dav/files/admin/A/'], 'a folder in the root that cannot be read: the root is unread, no items', json_encode($t));
	array_pop($a->holds);
	check($brief($ask([[1, $known]])) === '1 unchanged', 'readable again: the same fingerprint as before', $brief($ask([[1, $known]])));

	$d = $roots->roots[2] = $home->folder('D');
	for ($n = 1; $n <= 32; $n++) { $d = $d->folder((string)$n); }
	$d->file('on 33');
	check($brief($ask([2])) === '2 complete 34', 'folders on 32 levels and a file on the 33rd: complete', $brief($ask([2])));
	$d->folder('33')->file('on 34');
	$t = $ask([2])[0];
	check($t['reason'] === 'too_deep' && !in_array('on 34', array_column($t['items'], 'name'), true) && end($t['items'])['fileCount'] === 1, 'a folder on level 33: given with its count, what it holds not', $brief([$t]));

	$big = $roots->roots[3] = $home->folder('Big');
	$big->files(TreeReader::MAX_ITEMS - 1);
	$small = $roots->roots[4] = $home->folder('Small');
	$small->files(9);
	$smallKnown = $ask([4])[0]['fingerprint'];
	$cases = [
		'3 complete 50000, 4 deferred' => [3, 4],
		'3 complete 50000, 4 unchanged' => [3, [4, $smallKnown]],
		'4 complete 10, 3 deferred' => [4, 3],
		'99 not reachable, 3 complete 50000' => [99, 3],
	];
	foreach ($cases as $expected => $trees) {
		tally($brief($ask($trees)) === $expected, 'several trees share the room for items; an unchanged one takes none', $brief($ask($trees)));
	}
	$big->file('one more');
	check($brief($ask([3, 4])) === '3 too_many, 4 complete 10', 'one item too many: the first tree has none, the next is read', $brief($ask([3, 4])));

	$roots->roots[5] = new \RuntimeException('SELECT secret');
	check($brief($ask([5, 4])) === '5 unreadable 0, 4 complete 10' && $log->noted === ['the tree of Team Folder 5'], 'a folder that fails does not take the others with it', $brief($ask([5, 4])));

	// PHP refuses a limit below what it holds, so most of what it holds is made to be in use
	$ballast = str_repeat('x', 256 * 1024 * 1024);
	ini_set('memory_limit', (string)(memory_get_usage(true) + 16 * 1024 * 1024));
	check($brief($ask([1, 4])) === '1 too_many, 4 deferred', 'no memory left for the answer: the first tree too_many, the next deferred', $brief($ask([1, 4])));
	ini_set('memory_limit', '-1');

	finish();
}
