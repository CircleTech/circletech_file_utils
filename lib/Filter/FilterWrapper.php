<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use Icewind\Streams\CallbackWrapper;
use OC\Files\Storage\Wrapper\Wrapper;
use OCA\CircleTechFileUtils\Db\Violation;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCP\Files\ForbiddenException;
use OCP\Files\GenericFileException;
use OCP\Files\Storage\IStorage;
use OCP\Server;

/**
 * The folder filter at the storage: the check every writer passes, WebDAV or not.
 *
 * - An upload is written to a part file and renamed onto its name. The rename is where the content is judged:
 *   the part file is complete, its real name is known, and the old file is untouched. A refusal throws, and
 *   Nextcloud removes the part file itself.
 * - Moves and copies, also from another storage and of whole folders, are judged the same way.
 * - A direct write (no part file: in Nextcloud 35 every WebDAV overwrite of an existing file, bulk upload, another
 *   app saving through the files API) is judged by name before it starts. On a storage that uses part files it is
 *   then redirected into a part file of the wrapper's own, judged and renamed onto the target, as an upload is.
 *   On a storage without part files (object storage) the content is judged after the write: a new file that
 *   breaks an enforced rule is removed and refused; an overwritten file is reported, not removed, so that
 *   nothing is lost.
 * - A refusal is a RuleRefusedHttp (415 with the reason) while WebDAV serves the request, and a ForbiddenException
 *   for every other writer (an app saving through the files API, a background job), as before.
 * - A write that passes only because its account is exempt from a rule is noted for the page that sent it (Gate,
 *   ExemptNotes). It is written as if the rule did not exist.
 */
class FilterWrapper extends Wrapper {
	private Gate $gate;
	private string $mountPoint;
	private bool $isHome;
	private DavRequestState $davState;

	/** @param array{storage: IStorage, gate: Gate, mountPoint: string, isHome: bool, davState: DavRequestState} $parameters */
	public function __construct(array $parameters) {
		parent::__construct($parameters);
		$this->gate = $parameters['gate'];
		$this->mountPoint = $parameters['mountPoint'];
		$this->isHome = $parameters['isHome'];
		$this->davState = $parameters['davState'];
	}

	/**
	 * The exception that refuses a file. WebDAV passes its own exceptions through unchanged (File.php,
	 * convertToSabreException), also on the routes that map only ForbiddenException (moves, restores).
	 */
	private function refusal(string $message): \Exception {
		return $this->davState->isActive() ? new RuleRefusedHttp($message) : new ForbiddenException($message, false);
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		$exempt = $this->judgeArrival($this->getWrapperStorage(), $source, $target);
		return $this->arrived(parent::rename($source, $target), $exempt, $target);
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		$exempt = $this->judgeArrival($this->getWrapperStorage(), $source, $target);
		return $this->arrived(parent::copy($source, $target), $exempt, $target);
	}

	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		// within this storage the parent calls rename()
		$exempt = $sourceStorage === $this ? [] : $this->judgeArrival($sourceStorage, $sourceInternalPath, $targetInternalPath);
		return $this->arrived(parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath), $exempt, $targetInternalPath);
	}

	#[\Override]
	public function copyFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		// within this storage the parent calls copy()
		$exempt = $sourceStorage === $this ? [] : $this->judgeArrival($sourceStorage, $sourceInternalPath, $targetInternalPath);
		return $this->arrived(parent::copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath), $exempt, $targetInternalPath);
	}

	#[\Override]
	public function writeStream(string $path, $stream, ?int $size = null): int {
		$note = $this->exemptNote($path);
		$count = $this->judgedWriteStream($path, $stream, $size);
		$note?->__invoke();
		return $count;
	}

	/** @param resource $stream */
	private function judgedWriteStream(string $path, $stream, ?int $size): int {
		$rules = $this->directWriteRules($path);
		if ($rules === []) {
			return parent::writeStream($path, $stream, $size);
		}
		if ($this->usesPartFiles($path)) {
			$part = self::partPath($path);
			try {
				$count = parent::writeStream($part, $stream, $size);
			} catch (\Throwable $e) {
				$this->getWrapperStorage()->unlink($part);
				throw $e;
			}
			$this->commitPart($rules, $part, $path);
			return $count;
		}
		$existed = $this->getWrapperStorage()->file_exists($path);
		$count = parent::writeStream($path, $stream, $size);
		$this->judgeAfterWrite($rules, $path, $existed);
		return $count;
	}

	#[\Override]
	public function file_put_contents(string $path, mixed $data): int|float|false {
		$note = $this->exemptNote($path, true, is_string($data) ? $data : null);
		$result = $this->judgedFilePutContents($path, $data);
		if ($result !== false) {
			$note?->__invoke();
		}
		return $result;
	}

	private function judgedFilePutContents(string $path, mixed $data): int|float|false {
		$rules = $this->directWriteRules($path);
		if ($rules === []) {
			return parent::file_put_contents($path, $data);
		}
		if (is_string($data)) {
			// the content is in hand: judge it before anything is written
			$refusal = $this->gate->judgeFile($rules, $this->displayPath($path), $this->gate->stringDetector($data));
			if ($refusal !== null) {
				throw $this->refusal($refusal);
			}
			return parent::file_put_contents($path, $data);
		}
		if ($this->usesPartFiles($path)) {
			$part = self::partPath($path);
			$result = parent::file_put_contents($part, $data);
			if ($result === false) {
				$this->getWrapperStorage()->unlink($part);
				return false;
			}
			$this->commitPart($rules, $part, $path);
			return $result;
		}
		$existed = $this->getWrapperStorage()->file_exists($path);
		$result = parent::file_put_contents($path, $data);
		if ($result !== false) {
			$this->judgeAfterWrite($rules, $path, $existed);
		}
		return $result;
	}

	#[\Override]
	public function fopen(string $path, string $mode) {
		if (strpbrk($mode, 'waxc+') === false) {
			return parent::fopen($path, $mode);
		}
		$note = $this->exemptNote($path, $mode[0] === 'w');
		$stream = $this->judgedFopen($path, $mode);
		return $note !== null && is_resource($stream) ? CallbackWrapper::wrap($stream, null, null, $note) : $stream;
	}

	/** @return resource|false */
	private function judgedFopen(string $path, string $mode) {
		$rules = $this->directWriteRules($path);
		if ($rules === []) {
			return parent::fopen($path, $mode);
		}
		if ($mode[0] === 'w' && $this->usesPartFiles($path)) {
			// the caller writes into a part file, which replaces the file when it is closed and passes
			$part = self::partPath($path);
			$stream = parent::fopen($part, $mode);
			if (!is_resource($stream)) {
				return $stream;
			}
			return CallbackWrapper::wrap($stream, null, null, function () use ($rules, $part, $path): void {
				$this->commitPart($rules, $part, $path);
			});
		}
		// append and modify modes keep the old content: judged after the write
		$existed = $this->getWrapperStorage()->file_exists($path);
		$stream = parent::fopen($path, $mode);
		if (!is_resource($stream)) {
			return $stream;
		}
		return CallbackWrapper::wrap($stream, null, null, function () use ($rules, $path, $existed): void {
			$this->judgeAfterWrite($rules, $path, $existed);
		});
	}

	#[\Override]
	public function touch(string $path, ?int $mtime = null): bool {
		if ($this->getWrapperStorage()->file_exists($path)) {
			return parent::touch($path, $mtime);
		}
		$this->directWriteRules($path); // a new empty file: its name decides
		$note = $this->exemptNote($path, true, '');
		$touched = parent::touch($path, $mtime);
		if ($touched) {
			$note?->__invoke();
		}
		return $touched;
	}

	/**
	 * A file or a folder arriving at $target from $sourceStorage:$source.
	 *
	 * @return list<ActiveRule> the rules that would have refused it, had they not exempted the account; for arrived()
	 */
	private function judgeArrival(IStorage $sourceStorage, string $source, string $target): array {
		$rules = $this->rules($target);
		if ($rules !== []) {
			$display = $this->displayPath($target);
			$refusal = $sourceStorage->is_dir($source)
				? $this->gate->judgeTree($rules, $sourceStorage, $source, $display)
				: $this->gate->judgeFile($rules, $display, $this->gate->detector($sourceStorage, $source));
			if ($refusal !== null) {
				throw $this->refusal($refusal);
			}
		}
		$exempt = $this->exemptRules($target);
		return $exempt === [] ? [] : $this->gate->exemptArrival($exempt, $sourceStorage, $source, basename($target));
	}

	/**
	 * After the move or copy: a restore from the trash or of a version answers with success also when it failed, so only
	 * this result tells whether there is anything to note.
	 *
	 * @param list<ActiveRule> $exempt from judgeArrival()
	 */
	private function arrived(bool $done, array $exempt, string $target): bool {
		if ($done) {
			$this->gate->noteExempt($exempt, $this->displayPath($target));
		}
		return $done;
	}

	/**
	 * What to call after a direct write to $path has succeeded, when a rule exempts its writer: it notes the write if the
	 * rule would have refused it. Made before the write, because where the storage takes no part file, or the old
	 * content is kept, the filter refuses a file for its content only when the file is new.
	 *
	 * @param bool $replaces false: the write keeps the file's old content (append and modify modes)
	 * @param string|null $data the whole content, where the writer hands it over; the filter then always judges it first
	 */
	private function exemptNote(string $path, bool $replaces = true, ?string $data = null): ?\Closure {
		if (self::isPartFile($path)) {
			return null;
		}
		$rules = $this->exemptRules($path);
		if ($rules === []) {
			return null;
		}
		$storage = $this->getWrapperStorage();
		try {
			$detect = match (true) {
				$data !== null => $this->gate->stringDetector($data),
				($replaces && $this->usesPartFiles($path)) || !$storage->file_exists($path) => $this->gate->detector($storage, $path, true),
				default => null,
			};
		} catch (\Throwable) {
			return null; // only a message is lost
		}
		return function () use ($rules, $path, $detect): void {
			$this->gate->noteExemptFile($rules, $this->displayPath($path), $detect);
		};
	}

	/** A part file, Nextcloud's own or this wrapper's: judged when it is renamed onto its name. */
	private static function isPartFile(string $path): bool {
		return preg_match('/\.ocTransferId\d+\.part$/', $path) === 1;
	}

	/**
	 * The rules for a direct write to $path, after its name passed them; [] for part files, which are judged when
	 * they are renamed, and for paths no rule governs.
	 *
	 * @return list<ActiveRule>
	 * @throws ForbiddenException|RuleRefusedHttp when an enforced rule refuses the name (see refusal())
	 */
	private function directWriteRules(string $path): array {
		if (self::isPartFile($path)) {
			return [];
		}
		$rules = $this->rules($path);
		if ($rules !== []) {
			$refusal = $this->gate->judgeName($rules, $this->displayPath($path));
			if ($refusal !== null) {
				throw $this->refusal($refusal);
			}
		}
		return $rules;
	}

	/**
	 * Storages that write uploads to part files can take a direct write the same way: into a part file beside the
	 * target, judged, then renamed onto it. The old file stays as it was until the new content has passed.
	 * Not where the writer may not create files (an edit-only share or Team Folder rule): Nextcloud writes there
	 * directly because a part file cannot be made, and so must the wrapper.
	 */
	private function usesPartFiles(string $path): bool {
		$storage = $this->getWrapperStorage();
		if (!$storage->needsPartFile()) {
			return false;
		}
		$slash = strrpos($path, '/');
		return $storage->isCreatable($slash === false ? '' : substr($path, 0, $slash));
	}

	/**
	 * Whether a direct write into the folder goes through a part file, as usesPartFiles() decides for a file in it: then
	 * an overwrite is judged before it replaces the file, and refused. For the marks in Files (FolderMarks).
	 */
	public function takesPartFilesIn(string $folder): bool {
		return $this->usesPartFiles(rtrim($folder, '/') . '/x');
	}

	/** A part file beside $path, named as Nextcloud names its own, so the scanner and the trash bin skip it. */
	private static function partPath(string $path): string {
		$slash = strrpos($path, '/');
		$dir = $slash === false ? '' : substr($path, 0, $slash + 1);
		$name = $slash === false ? $path : substr($path, $slash + 1);
		return $dir . hash('xxh128', $name) . '.ocTransferId' . random_int(1, PHP_INT_MAX) . '.part';
	}

	/**
	 * @param list<ActiveRule> $rules
	 * @throws ForbiddenException|RuleRefusedHttp when an enforced rule refuses the content; the part file is gone then
	 */
	private function commitPart(array $rules, string $part, string $path): void {
		$storage = $this->getWrapperStorage();
		$refusal = $this->gate->judgeFile($rules, $this->displayPath($path), $this->gate->detector($storage, $part));
		if ($refusal !== null) {
			$storage->unlink($part);
			throw $this->refusal($refusal);
		}
		try {
			$moved = $storage->rename($part, $path);
		} catch (\Throwable) {
			$moved = false;
		}
		if (!$moved) {
			// a folder rule may forbid the rename that replaces the file; a copy of the checked content does not
			$source = $storage->fopen($part, 'r');
			$copied = is_resource($source) && $storage->file_put_contents($path, $source) !== false;
			if (is_resource($source)) {
				fclose($source);
			}
			$storage->unlink($part);
			if (!$copied) {
				throw new GenericFileException('Could not move the checked file into place');
			}
		}
	}

	/** @param list<ActiveRule> $rules */
	private function judgeAfterWrite(array $rules, string $path, bool $existed): void {
		$refusal = $this->gate->judgeFile($rules, $this->displayPath($path), $this->gate->detector($this->getWrapperStorage(), $path), !$existed, Violation::REASON_OVERWRITE);
		if ($refusal === null) {
			return;
		}
		$trash = null;
		try {
			$trash = Server::get(ITrashManager::class);
			$trash->pauseTrash();
		} catch (\Throwable) {
			$trash = null; // no trash bin
		}
		try {
			$this->getWrapperStorage()->unlink($path);
		} finally {
			$trash?->resumeTrash();
		}
		throw $this->refusal($refusal);
	}

	/** @return list<ActiveRule> the rules that bind the account writing now */
	private function rules(string $path): array {
		$path = ltrim($path, '/');
		return $this->isUserFile($path) ? $this->gate->rulesFor($this, $path) : [];
	}

	/** @return list<ActiveRule> the refusing rules that exempt the account writing now, for a request of a web page */
	private function exemptRules(string $path): array {
		$path = ltrim($path, '/');
		return $this->isUserFile($path) ? $this->gate->exemptRulesFor($this, $path) : [];
	}

	/** Versions, trash, uploads and caches of a home storage are not the user's files. */
	private function isUserFile(string $path): bool {
		return !$this->isHome || str_starts_with($path, 'files/');
	}

	/**
	 * The path as the storage's owner sees it, from the root of the file system: /alice/files/Folder/name.pdf.
	 * Reports name a file by this path whoever wrote it, so that the WebDAV plugin and the wrapper agree.
	 */
	public function displayPath(string $path): string {
		return rtrim($this->mountPoint, '/') . '/' . ltrim($path, '/');
	}
}
