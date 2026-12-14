<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Runs without Nextcloud: php tests/standalone/gate_marks_test.php
// Checks Gate::refusingRulesInto(), which tells Files which folders carry a rule's mark: the rules of the folder's own
// tag and of the tags above it, kept per storage and parent folder for one request. Team Folders without a storage of
// their own are jails on one storage and answer its id, so two of them must not share what was found for the other.
// Nextcloud's storage interface is stood in for here; the class under test is the app's own.

declare(strict_types=1);

namespace OCP\Files\Storage {
	if (!interface_exists(IStorage::class)) {
		interface IStorage {
		}
	}
}

namespace {
	require __DIR__ . '/autoload.php';
	require __DIR__ . '/report.php';

	use OCA\CircleTechFileUtils\Check\TypeList;
	use OCA\CircleTechFileUtils\Filter\ActiveRule;
	use OCA\CircleTechFileUtils\Filter\Gate;
	use OCA\CircleTechFileUtils\Filter\RuleRepository;

	/** A storage's file cache: path => file id */
	final class StandInCache {
		public function __construct(private array $ids) {
		}

		public function getId(string $path): int {
			return $this->ids[$path] ?? -1;
		}
	}

	/** A storage as Gate sees it: an id, which jails on one storage share, and a cache with its own root */
	final class StandInStorage implements \OCP\Files\Storage\IStorage {
		public function __construct(private string $id, private StandInCache $cache) {
		}

		public function getId(): string {
			return $this->id;
		}

		public function getCache(): StandInCache {
			return $this->cache;
		}
	}

	/** A gate over the rules: id => [enforced, tagged file ids] */
	function gate(array $rules): Gate {
		$active = [];
		$tagged = [];
		foreach ($rules as $id => [$enforced, $ids]) {
			$active[$id] = new ActiveRule($id, 'rule ' . $id, $enforced, new TypeList(TypeList::ALLOW, ['cedc']), [], 100 + $id);
			foreach ($ids as $fileId) {
				$tagged[$fileId][] = $id;
			}
		}
		$repository = (new ReflectionClass(RuleRepository::class))->newInstanceWithoutConstructor();
		(new ReflectionProperty($repository, 'state'))->setValue($repository, ['rules' => $active, 'tagged' => $tagged]);
		$gate = (new ReflectionClass(Gate::class))->newInstanceWithoutConstructor();
		(new ReflectionProperty($gate, 'rules'))->setValue($gate, $repository);
		return $gate;
	}

	function ids(array $rules): string {
		$ids = array_map(static fn (ActiveRule $r): int => $r->id, $rules);
		sort($ids);
		return implode(',', $ids) ?: '-';
	}

	// two Team Folders on the root storage (one id), each a jail with its own root; a home storage beside them
	$root = 'local::/var/www/html/data/';
	$tf1 = static fn () => new StandInStorage($root, new StandInCache(['' => 100, 'A' => 101, 'A/B' => 102]));
	$tf2 = static fn () => new StandInStorage($root, new StandInCache(['' => 200, 'A' => 201, 'A/B' => 202]));
	// rule 1 on Team Folder 1's root, rule 2 on Team Folder 2's folder A, rule 3 only reports, on Team Folder 2's root
	$rules = [1 => [true, [100]], 2 => [true, [201]], 3 => [false, [200]]];
	$want = [
		'tf1' => ['' => '1', 'A' => '1', 'A/B' => '1'],
		'tf2' => ['' => '-', 'A' => '2', 'A/B' => '2'],
	];
	foreach (['Team Folder 1 listed first' => ['tf1', 'tf2'], 'Team Folder 2 listed first' => ['tf2', 'tf1']] as $order => $folders) {
		$gate = gate($rules);
		$storages = ['tf1' => $tf1(), 'tf2' => $tf2()];
		foreach ($folders as $tf) {
			foreach (['' => 0, 'A' => 1, 'A/B' => 2] as $path => $offset) {
				$id = ($tf === 'tf1' ? 100 : 200) + $offset;
				$got = ids($gate->refusingRulesInto($storages[$tf], $path, $id));
				tally($got === $want[$tf][$path], 'jails of one storage: each folder gets the rules of its own Team Folder only, in either order',
					"$order: $tf/$path: " . $want[$tf][$path] . " expected, got $got");
			}
		}
	}

	// the same storage object asked twice, and a folder's own tag that only reports: no mark from it
	$gate = gate($rules);
	$s = $tf2();
	$first = ids($gate->refusingRulesInto($s, 'A/B', 202));
	$again = ids($gate->refusingRulesInto($s, 'A/B', 202));
	check($first === '2' && $again === '2', 'one storage asked twice: the same rules', "$first, $again");
	check(ids($gate->refusingRulesInto($s, '', 200)) === '-', 'a rule that only reports gives no rule here', '');

	finish();
}
