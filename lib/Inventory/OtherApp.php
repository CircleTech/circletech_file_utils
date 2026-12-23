<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

use OCP\Server;
use Psr\Container\ContainerExceptionInterface;

/**
 * Calls into other apps (Team Folders, Teams), whose classes are not public API and may change with any version. PHP
 * lets some changes pass in silence: instanceof a class that is gone is false, a property that is gone reads as null.
 * So each class, method, property and type is checked, and what is not as expected is Unsupported, never an empty answer.
 */
final class OtherApp {
	/** @throws Unsupported */
	public static function service(string $class): object {
		self::needClass($class);
		try {
			return Server::get($class);
		} catch (ContainerExceptionInterface) {
			throw new Unsupported('cannot make ' . $class);
		}
	}

	/** @throws Unsupported */
	public static function create(string $class): object {
		self::needClass($class);
		return new $class();
	}

	/** @throws Unsupported */
	public static function needClass(string $class): void {
		if (!class_exists($class)) {
			throw new Unsupported('no class ' . $class);
		}
	}

	/** @throws Unsupported */
	public static function call(object $object, string $method, mixed ...$args): mixed {
		if (!method_exists($object, $method)) {
			throw new Unsupported('no method ' . $object::class . '::' . $method);
		}
		return $object->$method(...$args);
	}

	/** @throws Unsupported */
	public static function property(object $object, string $name): mixed {
		if (!property_exists($object, $name)) {
			throw new Unsupported('no property ' . $object::class . '::$' . $name);
		}
		return $object->$name;
	}

	/** @throws Unsupported */
	public static function int(mixed $value, string $what): int {
		return is_int($value) ? $value : throw new Unsupported($what . ' is no integer');
	}

	/** @throws Unsupported */
	public static function string(mixed $value, string $what): string {
		return is_string($value) ? $value : throw new Unsupported($what . ' is no text');
	}

	/** @throws Unsupported */
	public static function bool(mixed $value, string $what): bool {
		return is_bool($value) ? $value : throw new Unsupported($what . ' is not true or false');
	}

	/**
	 * @return array<array-key, mixed>
	 * @throws Unsupported
	 */
	public static function array(mixed $value, string $what): array {
		return is_array($value) ? $value : throw new Unsupported($what . ' is no array');
	}
}
