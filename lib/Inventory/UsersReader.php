<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

use OCP\Accounts\IAccountManager;
use OCP\Files\FileInfo;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Util;

/** Every account, with the values GET /ocs/v1.php/cloud/users/{id} gives an administrator. */
class UsersReader {
	public function __construct(
		private IUserManager $users,
		private IAccountManager $accounts,
		private IConfig $config,
	) {
	}

	/**
	 * All accounts or an exception: a client may delete the accounts missing from the list, so none is skipped.
	 *
	 * @return array{items: list<array<string, mixed>>, lastLogins: array<string, int>}
	 */
	public function read(): array {
		$items = [];
		$lastLogins = [];
		foreach ($this->users->search('') as $user) {
			$id = $user->getUID();
			$account = $this->accounts->getAccount($user);
			$items[] = [
				'id' => $id,
				'displayname' => $user->getDisplayName(),
				'email' => $user->getSystemEMailAddress(),
				'phone' => $account->getProperty(IAccountManager::PROPERTY_PHONE)->getValue(),
				'address' => $account->getProperty(IAccountManager::PROPERTY_ADDRESS)->getValue(),
				'language' => $this->language($id),
				'quota' => self::quota($user),
				// the stored value, as the route gives it; IUser::isEnabled() also asks the user's backend
				'enabled' => $this->config->getUserValue($id, 'core', 'enabled', 'true') === 'true',
			];
			$lastLogins[$id] = $user->getLastLogin();
		}
		usort($items, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
		return ['items' => $items, 'lastLogins' => $lastLogins];
	}

	/** As IFactory::getUserLanguage() (NC:lib/private/L10N/Factory.php:436-464), but never the language of this request. */
	private function language(string $userId): string {
		$forced = $this->config->getSystemValue('force_language', false);
		if (is_string($forced)) {
			return $forced;
		}
		$stored = $this->config->getUserValue($userId, 'core', 'lang', '');
		return $stored !== '' ? $stored : $this->config->getSystemValueString('default_language', 'en');
	}

	/** In bytes; -3 without a limit (NC:apps/provisioning_api/lib/Controller/AUserDataOCSController.php:351-359). */
	private static function quota(IUser $user): int {
		$quota = $user->getQuota();
		$bytes = $quota === 'none' ? false : Util::computerFileSize($quota);
		return $bytes === false ? FileInfo::SPACE_UNLIMITED : (int)$bytes;
	}
}
