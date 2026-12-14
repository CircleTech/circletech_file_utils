<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use OCA\CircleTechFileUtils\Check\Classifier;
use OCA\CircleTechFileUtils\Check\Detection;
use OCA\CircleTechFileUtils\Check\FileKinds;
use OCA\CircleTechFileUtils\Check\Judge;
use OCA\CircleTechFileUtils\Check\StreamByteSource;
use OCA\CircleTechFileUtils\Check\StringByteSource;
use OCA\CircleTechFileUtils\Check\TypeList;
use OCA\CircleTechFileUtils\Check\Verdict;
use OCA\CircleTechFileUtils\Db\Violation;
use OCP\Files\Storage\IStorage;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * The folder filter's decisions: which rules govern a path, whether a file passes them, and what is reported.
 * The WebDAV plugin and the storage wrapper both decide through here.
 *
 * Every method answers with the message for the user when an enforced rule refuses the file, or null when the
 * file may be written. Violations that are let through (report mode, "cannot tell", cases where refusing would
 * lose an existing file) are reported here too.
 *
 * The exempt methods serve the message that Files shows to an exempt administrator. They refuse, report and log
 * nothing, and a fault in them never reaches the write.
 */
class Gate {
	public const TREE_MAX_FILES = 10000;
	public const TREE_MAX_CONTENT_FILES = 500;
	public const TREE_MAX_SECONDS = 30;
	/** the same for a folder that an exempt administrator brings in, which is checked only for a message */
	public const EXEMPT_TREE_MAX_SECONDS = 5;
	/** a stream that cannot seek is copied aside for the check, up to this size */
	private const MAX_UNSEEKABLE_COPY = 64 * 1024 * 1024;

	private Classifier $classifier;
	private ?IL10N $l = null;
	/** @var array<string, bool> user id => administrator, for the lifetime of this object: a web request, or a whole
	 *  background-job process (Nextcloud's own group cache lives as long) */
	private array $adminByUid = [];
	/** @var array<string, list<ActiveRule>> what governingRules() found above a folder, by storage and parent folder
	 *  (refusingRulesInto); for one request, which lists folders and writes nothing */
	private array $rulesAbove = [];
	/** @var \WeakMap<IStorage, string>|null storageKey() by storage object */
	private ?\WeakMap $storageKeys = null;

	public function __construct(
		private RuleRepository $rules,
		private Reporter $reporter,
		private IFactory $l10nFactory,
		private IUserSession $userSession,
		private LoggerInterface $logger,
		private IGroupManager $groupManager,
		private IRequest $request,
		private ExemptNotes $exemptNotes,
	) {
		$this->classifier = new Classifier();
	}

	/**
	 * The rules whose tag is on a folder above $internalPath, up to and including the storage's root, except those
	 * that exempt the account writing now. Every judged write asks this first.
	 *
	 * @return list<ActiveRule>
	 */
	public function rulesFor(IStorage $storage, string $internalPath): array {
		return array_values(array_filter($this->governingRules($storage, $internalPath), fn (ActiveRule $rule): bool => !$this->isExempt($rule)));
	}

	/**
	 * The rules above $internalPath that refuse files and exempt the account writing now, when a web page of Nextcloud
	 * sent the request; [] for every other client, whose writes are not looked at.
	 *
	 * @return list<ActiveRule>
	 */
	public function exemptRulesFor(IStorage $storage, string $internalPath): array {
		try {
			if (!$this->fromWebPage() || !$this->exemptAnywhere()) {
				return []; // before the walk up the folders, which asks the database
			}
			return array_values(array_filter($this->governingRules($storage, $internalPath), fn (ActiveRule $rule): bool => $rule->enforced && $this->isExempt($rule)));
		} catch (\Throwable) {
			return [];
		}
	}

	/** Whether a rule that refuses files exempts the account of this request, whatever folder it covers. */
	public function exemptAnywhere(): bool {
		foreach ($this->rules->rules() as $rule) {
			if ($rule->enforced && $this->isExempt($rule)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The rules that refuse files and judge what is written into a folder, whoever writes it: the folder's own tag and
	 * what governingRules() finds above the folder, as for a file written into it. For the marks in Files, which show what
	 * a rule enforces to everyone who looks, so the account's exemptions play no part. $storage and $folderPath as
	 * FilterPlugin::ruleStorage() gives them, $folderId the folder's id; the folders of one listing share the walk above
	 * them.
	 *
	 * @return list<ActiveRule>
	 */
	public function refusingRulesInto(IStorage $storage, string $folderPath, int $folderId): array {
		$tagged = $this->rules->taggedFolders();
		if ($tagged === []) {
			return [];
		}
		$folderPath = trim($folderPath, '/');
		// the walk depends on the parent alone (the root's own walk, of '', gives what its children's give). A storage
		// is named by its id and its root's file id: jails on one storage share its id (Jail::getId(),
		// NC:lib/private/Files/Storage/Wrapper/Jail.php:78-80), as Team Folders without a storage of their own do.
		$slash = strrpos($folderPath, '/');
		$key = $this->storageKey($storage) . "\n" . ($slash === false ? '' : substr($folderPath, 0, $slash));
		$found = [];
		foreach ($this->rulesAbove[$key] ??= $this->governingRules($storage, $folderPath) as $rule) {
			$found[$rule->id] = $rule;
		}
		foreach ($tagged[$folderId] ?? [] as $ruleId) {
			$rule = $this->rules->rule($ruleId);
			if ($rule !== null) {
				$found[$ruleId] = $rule;
			}
		}
		return array_values(array_filter($found, static fn (ActiveRule $rule): bool => $rule->enforced));
	}

	/** A storage as refusingRulesInto() tells storages apart: its id and its root's file id, read once per storage object. */
	private function storageKey(IStorage $storage): string {
		$this->storageKeys ??= new \WeakMap();
		return $this->storageKeys[$storage] ??= $storage->getId() . "\n" . $storage->getCache()->getId('');
	}

	/** @return list<ActiveRule> every rule whose tag is on a folder above $internalPath */
	private function governingRules(IStorage $storage, string $internalPath): array {
		$tagged = $this->rules->taggedFolders();
		if ($tagged === []) {
			return [];
		}
		$cache = $storage->getCache();
		$found = [];
		$path = trim($internalPath, '/');
		do {
			$slash = strrpos($path, '/');
			$path = $slash === false ? '' : substr($path, 0, $slash);
			$id = $cache->getId($path);
			foreach ($tagged[$id] ?? [] as $ruleId) {
				$rule = $this->rules->rule($ruleId);
				if ($rule !== null) {
					$found[$ruleId] = $rule;
				}
			}
		} while ($path !== '');
		return array_values($found);
	}

	/**
	 * Whether the rule exempts the account writing now, while it is an administrator. IGroupManager::isAdmin also says no
	 * for the session's own account from an address outside `allowed_admin_ranges`
	 * (NC:lib/private/Group/Manager.php:326-338). A public link has no account, nor has cron unless a job sets one (the
	 * filename-sanitizing job writes as the file's owner): without one, nothing is exempt.
	 */
	private function isExempt(ActiveRule $rule): bool {
		if ($rule->exemptAccounts === []) {
			return false;
		}
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		return $uid !== '' && in_array($uid, $rule->exemptAccounts, true) && $this->isAdmin($uid);
	}

	/**
	 * Nextcloud's pages mark their requests so (NC:core/src/utils/xhr-request.js, interceptRequests). The header is the
	 * client's own claim: it decides only whether the answer carries the message for an exempt administrator.
	 */
	private function fromWebPage(): bool {
		return in_array('XMLHttpRequest', array_map('trim', explode(',', $this->request->getHeader('X-Requested-With'))), true);
	}

	private function isAdmin(string $uid): bool {
		return $this->adminByUid[$uid] ??= $this->groupManager->isAdmin($uid);
	}

	/**
	 * The name rules, before anything is written.
	 *
	 * @param list<ActiveRule> $rules
	 * @param bool $onlyIfRefused true for a check ahead of the one that binds: it reports only when it refuses, and
	 *        leaves what is let through to be reported by the binding check
	 */
	public function judgeName(array $rules, string $path, bool $onlyIfRefused = false): ?string {
		if ($onlyIfRefused && $this->nameRefusal($rules, $path, false) === null) {
			return null;
		}
		return $this->nameRefusal($rules, $path, true);
	}

	/** @param list<ActiveRule> $rules */
	private function nameRefusal(array $rules, string $path, bool $report): ?string {
		$refusal = null;
		foreach ($rules as $rule) {
			$verdict = Judge::byName($rule->types, self::baseName($path));
			if ($verdict->code !== Verdict::CHECK_CONTENT) {
				$refusal ??= $this->apply($rule, $path, $verdict, true, null, $report);
			}
		}
		return $refusal;
	}

	/**
	 * Name and content of one file.
	 *
	 * @param list<ActiveRule> $rules
	 * @param callable(): Detection $detect called at most once, only when a rule needs the content
	 * @param bool $canRefuse false: a refusal would lose data, so it is reported with $reasonIfNot instead
	 */
	public function judgeFile(array $rules, string $path, callable $detect, bool $canRefuse = true, ?string $reasonIfNot = null): ?string {
		$name = self::baseName($path);
		$detection = null;
		$refusal = null;
		foreach ($rules as $rule) {
			$verdict = Judge::byName($rule->types, $name);
			if ($verdict->code === Verdict::CHECK_CONTENT) {
				$detection ??= $detect();
				$verdict = Judge::byContent($rule->types, $name, $detection);
			}
			$refusal ??= $this->apply($rule, $path, $verdict, $canRefuse, $reasonIfNot);
		}
		return $refusal;
	}

	/**
	 * A folder that arrives whole by a move or a copy: every file's name, and the content of the first
	 * TREE_MAX_CONTENT_FILES files within TREE_MAX_SECONDS. What lies beyond is reported once, not checked.
	 *
	 * @param list<ActiveRule> $rules
	 */
	public function judgeTree(array $rules, IStorage $source, string $sourcePath, string $targetPath): ?string {
		$cache = $source->getCache();
		$sourcePath = trim($sourcePath, '/');
		$started = microtime(true);
		$files = 0;
		$capped = false;
		$folders = [$sourcePath];
		while ($folders !== []) {
			$folder = array_shift($folders);
			foreach ($cache->getFolderContents($folder) as $entry) {
				$entryPath = (string)$entry->getPath();
				$target = $targetPath . substr($entryPath, strlen($sourcePath));
				if ($entry->getMimeType() === 'httpd/unix-directory') {
					$folders[] = $entryPath;
					continue;
				}
				if (++$files > self::TREE_MAX_FILES) {
					$this->reportCap($rules, $targetPath);
					return null;
				}
				if ($files > self::TREE_MAX_CONTENT_FILES || microtime(true) - $started > self::TREE_MAX_SECONDS) {
					$capped = true;
					$refusal = $this->judgeName($rules, $target);
				} else {
					$refusal = $this->judgeFile($rules, $target, $this->detector($source, $entryPath));
				}
				if ($refusal !== null) {
					return $refusal;
				}
			}
		}
		if ($capped) {
			$this->reportCap($rules, $targetPath);
		}
		return null;
	}

	/**
	 * Notes a file that an exempt administrator has written when the rules would have refused it from anyone else.
	 *
	 * @param list<ActiveRule> $rules from exemptRulesFor()
	 * @param (callable(): ?Detection)|null $detect null where the filter would not refuse the file for its content
	 */
	public function noteExemptFile(array $rules, string $path, ?callable $detect): void {
		try {
			$this->noteExempt($this->refusing($rules, self::baseName($path), $detect), $path);
		} catch (\Throwable) {
			// only a message is lost
		}
	}

	/** @param list<ActiveRule> $rules those that would have refused what now is at $path */
	public function noteExempt(array $rules, string $path): void {
		try {
			foreach ($rules as $rule) {
				$this->exemptNotes->add($rule->id, $rule->name, $path);
			}
		} catch (\Throwable) {
			// only a message is lost
		}
	}

	/**
	 * Which of the rules would have refused a file or a folder that arrives from $source. Asked before the move or copy,
	 * for noteExempt() once it has succeeded: a move takes the source away, and a process that died in this check
	 * between the move and Nextcloud's update of its index would leave the file where Files does not show it.
	 *
	 * @param list<ActiveRule> $rules from exemptRulesFor()
	 * @return list<ActiveRule>
	 */
	public function exemptArrival(array $rules, IStorage $source, string $sourcePath, string $targetName): array {
		try {
			return $source->is_dir($sourcePath)
				? $this->refusingTree($rules, $source, $sourcePath)
				: $this->refusing($rules, $targetName, $this->detector($source, $sourcePath, true));
		} catch (\Throwable) {
			return []; // only a message is lost
		}
	}

	/**
	 * The rules that refuse a file in the folder. Looks at no more than judgeTree() does, and for a shorter time.
	 *
	 * @param list<ActiveRule> $rules
	 * @return list<ActiveRule>
	 */
	private function refusingTree(array $rules, IStorage $source, string $sourcePath): array {
		$cache = $source->getCache();
		$until = microtime(true) + self::EXEMPT_TREE_MAX_SECONDS;
		$files = 0;
		$out = [];
		$folders = [trim($sourcePath, '/')];
		while ($folders !== []) {
			foreach ($cache->getFolderContents(array_shift($folders)) as $entry) {
				// at every entry: a tree may be long without holding a file
				if ($rules === [] || microtime(true) > $until) {
					return $out;
				}
				$entryPath = (string)$entry->getPath();
				if ($entry->getMimeType() === 'httpd/unix-directory') {
					$folders[] = $entryPath;
					continue;
				}
				if (++$files > self::TREE_MAX_FILES) {
					return $out;
				}
				$detect = $files > self::TREE_MAX_CONTENT_FILES ? null : $this->detector($source, $entryPath, true);
				$refusing = $this->refusing($rules, self::baseName($entryPath), $detect);
				$out = [...$out, ...$refusing];
				$rules = array_values(array_filter($rules, static fn (ActiveRule $rule): bool => !in_array($rule, $refusing, true)));
			}
		}
		return $out;
	}

	/**
	 * @param list<ActiveRule> $rules
	 * @param (callable(): ?Detection)|null $detect called at most once; null, or an answer of null: the name alone decides
	 * @return list<ActiveRule> those that refuse the file
	 */
	private function refusing(array $rules, string $name, ?callable $detect): array {
		$detection = null;
		$out = [];
		foreach ($rules as $rule) {
			$verdict = Judge::byName($rule->types, $name);
			if ($verdict->code === Verdict::CHECK_CONTENT && $detect !== null) {
				$detection ??= $detect();
				if ($detection === null) {
					$detect = null;
				} else {
					$verdict = Judge::byContent($rule->types, $name, $detection);
				}
			}
			if (!$verdict->allowed) {
				$out[] = $rule;
			}
		}
		return $out;
	}

	/**
	 * @param bool $quiet true, for an exempt administrator's message: a check that fails writes no log line, and a stream
	 *                    that cannot seek gives null instead of being copied aside
	 * @return callable(): ?Detection the content of a file in a storage, read through that storage; null only when $quiet
	 * @psalm-return ($quiet is true ? (callable(): ?Detection) : (callable(): Detection))
	 */
	public function detector(IStorage $storage, string $path, bool $quiet = false): callable {
		return function () use ($storage, $path, $quiet): ?Detection {
			$size = $storage->filesize($path);
			if ($size === 0) {
				return Detection::empty();
			}
			$stream = $storage->fopen($path, 'r');
			if (!is_resource($stream) || !is_int($size) && !is_float($size)) {
				return Detection::cannotTell(FileKinds::all(), 'unreadable');
			}
			try {
				if ($quiet && !(stream_get_meta_data($stream)['seekable'] ?? false)) {
					return null;
				}
				$detection = $this->classifyStream($stream, (int)$size);
				if ($this->classifier->lastError !== null && !$quiet) {
					$this->logger->warning('The content check failed on "' . $path . '"; the file counts as one it cannot tell', [
						'app' => 'circletech_file_utils',
						'exception' => $this->classifier->lastError,
					]);
				}
				return $detection;
			} finally {
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
		};
	}

	/** @return callable(): Detection the content of a write that hands over the whole content as a string */
	public function stringDetector(string $data): callable {
		return fn (): Detection => $this->classifier->classify(new StringByteSource($data));
	}

	/** @param resource $stream */
	private function classifyStream($stream, int $size): Detection {
		if (stream_get_meta_data($stream)['seekable'] ?? false) {
			return $this->classifier->classify(new StreamByteSource($stream, $size));
		}
		if ($size > self::MAX_UNSEEKABLE_COPY) {
			return Detection::cannotTell(FileKinds::all(), 'unreadable');
		}
		$copy = fopen('php://temp/maxmemory:' . (4 * 1024 * 1024), 'w+b');
		if ($copy === false) {
			return Detection::cannotTell(FileKinds::all(), 'unreadable');
		}
		try {
			$copied = stream_copy_to_stream($stream, $copy, self::MAX_UNSEEKABLE_COPY);
			if ($copied !== $size) {
				return Detection::cannotTell(FileKinds::all(), 'unreadable');
			}
			return $this->classifier->classify(new StreamByteSource($copy, $size));
		} finally {
			fclose($copy);
		}
	}

	/**
	 * Records the verdict when it is a violation; answers the refusal message when the file must be refused.
	 *
	 * @param bool $report false: decide only, record nothing
	 */
	private function apply(ActiveRule $rule, string $path, Verdict $verdict, bool $canRefuse, ?string $reasonIfNot, bool $report = true): ?string {
		if ($verdict->allowed && $verdict->code !== Verdict::CANNOT_TELL) {
			return null;
		}
		$userId = $this->userSession->getUser()?->getUID();
		$detected = $verdict->detection?->kind;
		$record = function (bool $refused, ?string $reason) use ($report, $rule, $userId, $path, $verdict, $detected): void {
			if ($report) {
				$this->reporter->record($rule, $userId, $path, $verdict->code, $refused, $reason, $verdict->nameKind, $detected);
			}
		};
		if ($verdict->allowed) {
			$record(false, Violation::REASON_CANNOT_TELL);
			return null;
		}
		if (!$rule->enforced) {
			$record(false, Violation::REASON_REPORT_MODE);
			return null;
		}
		if (!$canRefuse) {
			$record(false, $reasonIfNot);
			return null;
		}
		$record(true, null);
		return $this->message($rule, self::baseName($path), $verdict);
	}

	/** @param list<ActiveRule> $rules */
	private function reportCap(array $rules, string $targetPath): void {
		$userId = $this->userSession->getUser()?->getUID();
		foreach ($rules as $rule) {
			$this->reporter->record($rule, $userId, $targetPath, Verdict::CANNOT_TELL, false, Violation::REASON_FOLDER_CAP, null, null);
		}
	}

	private function message(ActiveRule $rule, string $name, Verdict $verdict): string {
		$l = $this->l ??= $this->l10nFactory->get('circletech_file_utils');
		$detection = $verdict->detection;
		if ($verdict->code === Verdict::REFUSE_NAME) {
			return $l->t('"%1$s" is not allowed here: the folder rule "%2$s" does not accept this file type.', [$name, $rule->name]);
		}
		if ($verdict->code === Verdict::REFUSE_SIZE) {
			return $l->t('"%1$s" is not allowed here: the folder rule "%2$s" accepts this name only for small helper files such as lock files, of at most %3$s.', [$name, $rule->name, Util::humanFileSize(Judge::ALWAYS_ALLOWED_MAX_BYTES)]);
		}
		if ($verdict->code === Verdict::CANNOT_TELL || $detection === null) {
			return $l->t('"%1$s" is not allowed here: the folder rule "%2$s" needs its content checked, and the check could not decide.', [$name, $rule->name]);
		}
		$claimed = $verdict->nameKind !== null && $rule->types->list === TypeList::ALLOW && in_array($verdict->nameKind, $rule->types->kinds, true);
		if ($claimed) {
			if (!$detection->certain || $detection->kind === FileKinds::UNKNOWN) {
				return $l->t('"%1$s" is not allowed here: its content is not of the type "%3$s" (folder rule "%2$s").', [$name, $rule->name, KindLabels::label($l, $verdict->nameKind)]);
			}
			return $l->t('"%1$s" is not allowed here: its content is of the type "%3$s", but its name suggests the type "%4$s" (folder rule "%2$s").', [$name, $rule->name, KindLabels::label($l, $detection->kind), KindLabels::label($l, $verdict->nameKind)]);
		}
		return $l->t('"%1$s" is not allowed here: its content is of the type "%3$s", which the folder rule "%2$s" does not accept.', [$name, $rule->name, KindLabels::label($l, $detection->kind)]);
	}

	private static function baseName(string $path): string {
		$slash = strrpos($path, '/');
		return $slash === false ? $path : substr($path, $slash + 1);
	}
}
