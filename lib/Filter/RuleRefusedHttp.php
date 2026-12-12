<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Filter;

use Sabre\DAV\Exception\UnsupportedMediaType;
use Sabre\DAV\Server;

/**
 * A folder rule refused a file during a WebDAV request: 415 with the sentence that names the file and the rule, and
 * the header "X-CFU-Rule: refused", which tells a client this refusal from another app's 415 (an antivirus app).
 *
 * Not 403: the Files web page shows a fixed "Operation is blocked by access control" for every 403 and drops the
 * server's message, while it shows the message of a 415. The WebDAV plugin keeps these out of Nextcloud's
 * exception log (FilterPlugin::onException); the app writes its own warning for each refusal.
 */
final class RuleRefusedHttp extends UnsupportedMediaType {
	public const HEADER = 'X-CFU-Rule';

	/** @return array<string, string> */
	public function getHTTPHeaders(Server $server): array {
		return [self::HEADER => 'refused'];
	}
}
