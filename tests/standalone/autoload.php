<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Class loading for the standalone tests, which run without Nextcloud.

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
	$prefix = 'OCA\\CircleTechFileUtils\\';
	if (str_starts_with($class, $prefix)) {
		$file = __DIR__ . '/../../lib/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
});
