<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Compose;

use Sabre\DAV\Exception\Forbidden;
use Sabre\HTTP\ResponseInterface;

/**
 * Why a file cannot be composed, in the `X-CFU-Refused` header of a 403, so the client uploads the file whole
 * instead. A 403 without the header is a permission the user lacks; a 501 with `X-CFU-Feature: off`
 * (AppSettings::OFF_HEADER), a server where compose is switched off.
 */
final class ComposeRefused {
	/** this file's storage is not one compose supports (version 1: local storage only), or the server keeps part files elsewhere */
	public const STORAGE = 'storage';
	/** server-side encryption is on */
	public const ENCRYPTED = 'encrypted';
	/** the folder is end-to-end encrypted */
	public const E2EE = 'e2ee';
	/** the user may not create and delete files in the folder, so no part file can be made and removed */
	public const PERMISSIONS = 'permissions';
	/** file locking is off on this server, and nothing would keep the file from changing while it is copied */
	public const LOCKING = 'locking';
	/** the file is a CryptoCult container and the manifest does not keep its data in place */
	public const CONTAINER = 'container';

	/**
	 * The header goes on the response itself, which sabre keeps when it answers the exception (Server.php, start()).
	 * The exception is sabre's own Forbidden: Nextcloud logs it at debug level, as it does its own refusals
	 * (ExceptionLoggerPlugin), and sabre at info level, as every 4xx (CorePlugin::exception()). A class of the app's own,
	 * or any 5xx, would be logged as an error at every refused request.
	 */
	public static function refuse(ResponseInterface $response, string $reason, string $message): Forbidden {
		$response->setHeader('X-CFU-Refused', $reason);
		return new Forbidden($message);
	}
}
