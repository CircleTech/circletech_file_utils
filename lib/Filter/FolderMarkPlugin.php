<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use OCA\DAV\Connector\Sabre\Directory;
use Psr\Log\LoggerInterface;
use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;

/**
 * The WebDAV properties of the folder rules' marks in the Files app (FolderMarks), computed only when a client asks:
 * - PROPERTY, which mark a folder's icon carries: "containers" for the CryptoCult mark, "types" for the filter; absent
 *   otherwise and on files. It describes the rule's form, not what the folder holds.
 * - RULES_PROPERTY, the rules that give the mark, for the box Files shows on the folder: a JSON list of
 *   {"name", "list" ("allow" or "deny"), "containers" (true: only CryptoCult containers), "types" (the type names in the
 *   account's language, extensions as ".ext")}; absent where there is no mark.
 */
class FolderMarkPlugin extends ServerPlugin {
	public const PROPERTY = '{http://nextcloud.org/ns}circletech-folder-rule';
	public const RULES_PROPERTY = '{http://nextcloud.org/ns}circletech-folder-rules';

	/** one warning per request: a fault that stays would come again for every folder of a listing */
	private bool $warned = false;

	public function __construct(
		private FolderMarks $marks,
		private LoggerInterface $logger,
	) {
	}

	public function initialize(Server $server): void {
		$server->protectedProperties[] = self::PROPERTY;
		$server->protectedProperties[] = self::RULES_PROPERTY;
		$server->on('propFind', [$this, 'propFind']);
	}

	public function propFind(PropFind $propFind, INode $node): void {
		if (!$node instanceof Directory) {
			return;
		}
		$propFind->handle(self::PROPERTY, function () use ($node): ?string {
			try {
				return $this->marks->markOf($node->getFileInfo());
			} catch (\Throwable $e) {
				$this->warn($e);
				return null;
			}
		});
		$propFind->handle(self::RULES_PROPERTY, function () use ($node): ?string {
			try {
				$rules = $this->marks->rulesOf($node->getFileInfo());
				// non-ASCII as \u escapes: a name with U+FFFE or U+FFFF would otherwise make the answer's XML ill-formed
				return $rules === [] ? null : json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
			} catch (\Throwable $e) {
				$this->warn($e);
				return null;
			}
		});
	}

	/** A listing never fails for a mark: the folder shows none, and the fault is logged once per request. */
	private function warn(\Throwable $e): void {
		if (!$this->warned) {
			$this->warned = true;
			$this->logger->warning('Cannot tell the folder rule mark of a folder; this request shows no mark where that fails', ['app' => 'circletech_file_utils', 'exception' => $e]);
		}
	}
}
