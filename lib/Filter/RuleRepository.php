<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use OCA\CircleTechFileUtils\Db\RuleMapper;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IMemcache;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * The rules that are switched on and the folders their tags are on, kept in the memory cache for a minute and dropped
 * when a rule or a tag assignment changes. A server without rules pays one cache read per write and no query.
 */
class RuleRepository {
	/** the rules are cached under "state-<generation>" */
	private const CACHE_KEY = 'state';
	private const CACHE_TTL = 60;
	/**
	 * Changes with every invalidate(). Rules are stored under the generation read before they were loaded, so rules
	 * read across a change land under a key that no request reads any more.
	 */
	private const GENERATION_KEY = 'generation';
	private const GENERATION_TTL = 3600;

	private ICache $cache;
	/** @var array{rules: array<int, ActiveRule>, tagged: array<int, list<int>>}|null */
	private ?array $state = null;

	public function __construct(
		private RuleMapper $mapper,
		private ISystemTagObjectMapper $tagMapper,
		ICacheFactory $cacheFactory,
		private LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->createDistributed('circletech_file_utils');
	}

	/** @return array<int, list<int>> folder file id => ids of the rules tagged on it */
	public function taggedFolders(): array {
		return $this->state()['tagged'];
	}

	public function rule(int $id): ?ActiveRule {
		return $this->state()['rules'][$id] ?? null;
	}

	/** @return array<int, ActiveRule> every rule that is switched on, by its id */
	public function rules(): array {
		return $this->state()['rules'];
	}

	public function invalidate(): void {
		$this->state = null;
		// the rules of the old generation are read no more and expire with their time to live
		$this->cache->set(self::GENERATION_KEY, bin2hex(random_bytes(8)), self::GENERATION_TTL);
	}

	/** @return array{rules: array<int, ActiveRule>, tagged: array<int, list<int>>} */
	private function state(): array {
		if ($this->state !== null) {
			return $this->state;
		}
		$generation = $this->generation();
		$key = $generation === null ? null : self::CACHE_KEY . '-' . $generation;
		$raw = $key === null ? null : $this->cache->get($key);
		if (!is_array($raw)) {
			$raw = $this->load();
			// under the generation read before loading: if a rule changed meanwhile (a switch, for example), no request
			// reads this key any more
			if ($key !== null) {
				$this->cache->set($key, $raw, self::CACHE_TTL);
			}
		}
		$rules = [];
		foreach ($raw['rules'] ?? [] as $data) {
			$rule = ActiveRule::fromArray($data);
			if ($rule !== null) {
				$rules[$rule->id] = $rule;
			}
		}
		$tagged = [];
		foreach ($raw['tagged'] ?? [] as $fileId => $ruleIds) {
			$tagged[(int)$fileId] = array_values(array_filter(array_map('intval', $ruleIds), static fn (int $id): bool => isset($rules[$id])));
		}
		return $this->state = ['rules' => $rules, 'tagged' => array_filter($tagged)];
	}

	/** The cache's generation; a new one when it has none (expired or evicted); null when the cache keeps none. */
	private function generation(): ?string {
		$generation = $this->cache->get(self::GENERATION_KEY);
		if (!is_string($generation) || $generation === '') {
			// add() where the cache has it: of two requests that both found none, both use the one stored first. With
			// set() one of them may store its rules under a generation nobody reads: wasted, never stale, because the
			// generation is read back before the rules are loaded.
			$new = bin2hex(random_bytes(8));
			if ($this->cache instanceof IMemcache) {
				$this->cache->add(self::GENERATION_KEY, $new, self::GENERATION_TTL);
			} else {
				$this->cache->set(self::GENERATION_KEY, $new, self::GENERATION_TTL);
			}
			$generation = $this->cache->get(self::GENERATION_KEY);
		}
		return is_string($generation) && $generation !== '' ? $generation : null;
	}

	/** @return array{rules: list<array<string, mixed>>, tagged: array<int, list<int>>} */
	private function load(): array {
		$rules = [];
		$tagged = [];
		try {
			foreach ($this->mapper->findAll() as $rule) {
				// switched off: no route judges or reports it, whatever folders carry its tag
				if (!$rule->isEnabled()) {
					continue;
				}
				try {
					$ids = $this->tagMapper->getObjectIdsForTags((string)$rule->getTagId(), 'files');
				} catch (TagNotFoundException) {
					// the tag was deleted in Nextcloud: the rule covers no folder, the others still apply
					continue;
				}
				$rules[] = $rule->jsonSerialize();
				foreach ($ids as $fileId) {
					$tagged[(int)$fileId][] = $rule->getId();
				}
			}
		} catch (\Throwable $e) {
			// a missing table during installation must not break every write
			$this->logger->error('Cannot load the folder rules', ['app' => 'circletech_file_utils', 'exception' => $e]);
		}
		return ['rules' => $rules, 'tagged' => $tagged];
	}
}
