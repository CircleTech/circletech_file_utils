<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use OC\Files\Storage\Wrapper\Jail;
use OC\Files\Storage\Wrapper\Wrapper;
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\Node;
use OCA\DAV\Upload\FutureFile;
use OCA\DAV\Upload\UploadHome;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use Sabre\DAV\ICollection;
use Sabre\DAV\INode;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * The folder filter at WebDAV: refuses a file before it is uploaded or moved, with a 415 that carries the reason
 * (RuleRefusedHttp).
 *
 * Uploads are judged by name here (their content does not exist yet; the storage wrapper judges it), a chunked
 * upload already when it starts (beforeMkcol). A move or copy is judged whole, content included, before Sabre deletes
 * a file at its destination (NC:3rdparty/sabre/dav/lib/DAV/CorePlugin.php, httpMove and httpCopy).
 */
class FilterPlugin extends ServerPlugin {
	private ?Server $server = null;

	public function __construct(
		private Gate $gate,
		private DavRequestState $davState,
	) {
	}

	public function initialize(Server $server): void {
		$this->server = $server;
		// from here on the storage wrapper answers a refusal as this plugin does
		$this->davState->begin();
		// before the quota plugin (10) and the chunked-upload plugins (90, 100), which act on these events
		$server->on('beforeCreateFile', [$this, 'beforeCreateFile'], 5);
		$server->on('beforeWriteContent', [$this, 'beforeWriteContent'], 5);
		$server->on('beforeMove', [$this, 'beforeMove'], 5);
		$server->on('beforeCopy', [$this, 'beforeCopy'], 5);
		// after Nextcloud's own checks of the request, which Sabre runs in one order with this event's listeners:
		// authentication (10), the public server's tree (30, NC:apps/dav/lib/Connector/Sabre/ServerFactory.php), a public
		// link's share (100, PublicLinkCheckPlugin), too old clients (200, BlockLegacyClientPlugin)
		$server->on('beforeMethod:MKCOL', [$this, 'beforeMkcol'], 250);
		// before Nextcloud's exception logger (10)
		$server->on('exception', [$this, 'onException'], 5);
	}

	/**
	 * A refusal of ours is an answer, not a fault: Nextcloud's exception logger would write a 415 as an error (it
	 * knows only its own list of expected exceptions), so the event stops here for it. The app's own warning for the
	 * refusal is already written. A refused chunked upload loses its uploaded pieces, as Nextcloud's chunking plugin
	 * does for its own refusals (apps/dav/lib/Upload/ChunkingPlugin.php, performMove).
	 */
	public function onException(\Throwable $e): ?bool {
		if (!$e instanceof RuleRefusedHttp) {
			return null;
		}
		if ($this->server !== null && $this->server->httpRequest->getMethod() === 'MOVE') {
			try {
				$source = $this->server->tree->getNodeForPath($this->server->getRequestUri());
				if ($source instanceof FutureFile) {
					$source->delete();
				}
			} catch (\Throwable) {
				// the pieces are left for Nextcloud's daily cleanup of old uploads
			}
		}
		return false;
	}

	public function getPluginName(): string {
		return 'circletech_file_utils_filter';
	}

	/** @param resource|string|null $data */
	public function beforeCreateFile(string $uri, &$data, ICollection $parent, &$modified): bool {
		if ($parent instanceof Node) {
			$this->judgeName($parent, basename($uri));
		}
		return true;
	}

	/** @param resource|string|null $data */
	public function beforeWriteContent(string $uri, INode $node, &$data, &$modified): bool {
		if ($node instanceof Node) {
			$folder = $node->getNode()->getParent();
			[$storage, $internal] = self::ruleStorage($folder->getStorage(), $folder->getInternalPath() . '/' . $node->getName());
			$display = self::displayPath($storage, $internal, $node->getPath());
			$this->refuse($this->gate->judgeName($this->gate->rulesFor($storage, $internal), $display));
			$this->noteExemptName($storage, $internal, $display);
		}
		return true;
	}

	/**
	 * A chunked upload starts with a MKCOL of uploads/<owner>/<id> whose Destination header names the file it will
	 * become. A name that a rule refuses is refused here, before the pieces are uploaded. The final MOVE still
	 * judges: rules may change in between, and clients that send no Destination reach only that check.
	 *
	 * Not for requests from Nextcloud's own web pages: the Files page's uploader does not catch a refused MKCOL and
	 * shows the upload as running for ever (Nextcloud 35). They are refused at the MOVE, where the page shows why.
	 * The header is the client's own claim; it decides only how early a refusal comes, not whether.
	 */
	public function beforeMkcol(RequestInterface $request, ResponseInterface $response): bool {
		if ($this->server === null || !$request->hasHeader('Destination') || self::fromWebPage($request)) {
			return true;
		}
		$target = $this->uploadTarget($request);
		if ($target !== null) {
			try {
				$this->judgeName($target[0], $target[1], true);
			} catch (RuleRefusedHttp $e) {
				throw $e;
			} catch (\Throwable) {
				// an early check only: the final MOVE judges, and meets the same fault if it lasts
			}
		}
		return true;
	}

	/**
	 * The folder and the name that a chunked upload's MKCOL names, or null when the request is not one or its
	 * Destination does not lead to a folder of this server: the final MOVE judges then.
	 *
	 * @return array{0: Directory, 1: string}|null
	 */
	private function uploadTarget(RequestInterface $request): ?array {
		try {
			// uploads/<owner>/<id>; the old WebDAV address has a user's folder called "uploads" at that place
			$parts = explode('/', trim($request->getPath(), '/'));
			if (count($parts) !== 3 || $parts[0] !== 'uploads'
				|| !$this->server->tree->getNodeForPath($parts[0] . '/' . $parts[1]) instanceof UploadHome) {
				return null;
			}
			$destination = $this->server->calculateUri($request->getHeader('Destination'));
			$name = basename($destination);
			$parentPath = dirname($destination);
			$parent = $this->server->tree->getNodeForPath($parentPath === '.' ? '' : $parentPath);
			// a name ".." stays when it was sent encoded (%2e%2e); Nextcloud refuses it at the MOVE before any rule
			return $parent instanceof Directory && !in_array($name, ['', '.', '..'], true) ? [$parent, $name] : null;
		} catch (\Throwable) {
			return null;
		}
	}

	/** As Nextcloud tells its own pages' requests apart (NC:apps/dav/appinfo/v2/publicremote.php:107). */
	private static function fromWebPage(RequestInterface $request): bool {
		return in_array('XMLHttpRequest', explode(',', $request->getHeader('X-Requested-With') ?? ''), true);
	}

	public function beforeMove(string $source, string $destination): bool {
		return $this->judgeArrival($source, $destination, true);
	}

	public function beforeCopy(string $source, string $destination): bool {
		return $this->judgeArrival($source, $destination, false);
	}

	private function judgeArrival(string $source, string $destination, bool $isMove): bool {
		if ($this->server === null) {
			return true;
		}
		$parentPath = dirname($destination);
		$parent = $this->server->tree->getNodeForPath($parentPath === '.' ? '' : $parentPath);
		if (!$parent instanceof Node) {
			return true;
		}
		$sourceNode = $this->server->tree->getNodeForPath($source);
		if (!$sourceNode instanceof Node) {
			// a chunked upload being assembled: its content is judged when it is written
			$this->judgeName($parent, basename($destination));
			return true;
		}
		$folder = $parent->getNode();
		$name = basename($destination);
		[$storage, $internal] = self::ruleStorage($folder->getStorage(), $folder->getInternalPath() . '/' . $name);
		$from = $sourceNode->getNode();
		$target = self::displayPath($storage, $internal, $folder->getPath() . '/' . $name);
		$rules = $this->gate->rulesFor($storage, $internal);
		if ($rules !== []) {
			$this->refuse($from->getType() === \OCP\Files\FileInfo::TYPE_FOLDER
				? $this->gate->judgeTree($rules, $from->getStorage(), $from->getInternalPath(), $target)
				: $this->gate->judgeFile($rules, $target, $this->gate->detector($from->getStorage(), $from->getInternalPath())));
		}
		$this->noteExemptArrival($from, $storage, $internal, $target, $isMove);
		return true;
	}

	/**
	 * Notes an arrival that rules would have refused from an account they do not exempt, where the storage wrapper does
	 * not see it: into a folder of another server, and a received share that is moved (Nextcloud moves the mount,
	 * NC:lib/private/Files/View.php, rename). Such a move or copy that fails does not answer with success, and the page
	 * ignores its header.
	 */
	private function noteExemptArrival(\OCP\Files\Node $from, IStorage $storage, string $internal, string $target, bool $isMove): void {
		try {
			$movesMount = $isMove && $from->getInternalPath() === '';
			if (!$movesMount && $storage->instanceOfStorage(FilterWrapper::class)) {
				return;
			}
			$rules = $this->gate->exemptRulesFor($storage, $internal);
			if ($rules !== []) {
				$this->gate->noteExempt($this->gate->exemptArrival($rules, $from->getStorage(), $from->getInternalPath(), basename($target)), $target);
			}
		} catch (\Throwable) {
			// only a message is lost
		}
	}

	private function judgeName(Node $parent, string $name, bool $onlyIfRefused = false): void {
		$folder = $parent->getNode();
		[$storage, $internal] = self::ruleStorage($folder->getStorage(), $folder->getInternalPath() . '/' . $name);
		$display = self::displayPath($storage, $internal, $folder->getPath() . '/' . $name);
		$rules = $this->gate->rulesFor($storage, $internal);
		if ($rules !== []) {
			$this->refuse($this->gate->judgeName($rules, $display, $onlyIfRefused));
		}
		$this->noteExemptName($storage, $internal, $display);
	}

	/**
	 * Notes a name that rules would have refused from an account they do not exempt. The storage wrapper notes most of
	 * these writes again (ExemptNotes counts a path once), but not one into a folder of another server, nor, on object
	 * storage, an overwrite by an upload in pieces.
	 */
	private function noteExemptName(IStorage $storage, string $internal, string $display): void {
		$rules = $this->gate->exemptRulesFor($storage, $internal);
		if ($rules !== []) {
			$this->gate->noteExemptFile($rules, $display, null);
		}
	}

	private function refuse(?string $message): void {
		if ($message !== null) {
			throw new RuleRefusedHttp($message);
		}
	}

	/**
	 * The path reports use: the owner's, as the storage wrapper gives it, so that a file written through a share
	 * is reported once and under the folder that carries the rule. $fallback when the storage is not wrapped.
	 */
	private static function displayPath(IStorage $storage, string $internalPath, string $fallback): string {
		$s = $storage;
		while ($s instanceof Wrapper) {
			if ($s instanceof FilterWrapper) {
				return $s->displayPath($internalPath);
			}
			$s = $s->getWrapperStorage();
		}
		return $fallback;
	}

	/**
	 * Where a path's rules are looked up. A share is a window onto its owner's storage, and the folders above
	 * the shared folder (which may carry the rule's tag) exist only there. Also for the marks in Files (FolderMarks).
	 *
	 * @return array{0: IStorage, 1: string}
	 */
	public static function ruleStorage(IStorage $storage, string $internalPath): array {
		if (!$storage->instanceOfStorage(ISharedStorage::class)) {
			return [$storage, ltrim($internalPath, '/')];
		}
		$s = $storage;
		while (!$s instanceof Jail && $s instanceof Wrapper) {
			$s = $s->getWrapperStorage();
		}
		if ($s instanceof Jail) {
			// the path first: a share binds to its owner's storage when the path is asked for
			$unjailed = ltrim($s->getUnjailedPath(ltrim($internalPath, '/')), '/');
			return [$s->getUnjailedStorage(), $unjailed];
		}
		return [$storage, ltrim($internalPath, '/')];
	}
}
