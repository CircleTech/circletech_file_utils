<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Sandbox;

use OCA\DAV\Connector\Sabre\Node;
use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;

/**
 * The WebDAV property that tells the Files app where a file or folder is: "root" for the root of a Kraken Sandbox,
 * "inside" below one; absent elsewhere. Computed only when a client asks for it.
 */
class SandboxPlugin extends ServerPlugin {
	public const PROPERTY = '{http://nextcloud.org/ns}circletech-sandbox';

	public function __construct(
		private SandboxTag $sandbox,
	) {
	}

	public function initialize(Server $server): void {
		$server->protectedProperties[] = self::PROPERTY;
		$server->on('propFind', [$this, 'propFind']);
	}

	public function propFind(PropFind $propFind, INode $node): void {
		if (!$node instanceof Node) {
			return;
		}
		$propFind->handle(self::PROPERTY, fn (): ?string => $this->sandbox->placeOf($node->getFileInfo()));
	}
}
