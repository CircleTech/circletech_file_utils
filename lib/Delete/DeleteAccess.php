<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Delete;

use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\IGroupManager;
use OCP\IUser;

/** Who may delete files with versions and previews: the members of the groups an administrator chose. */
class DeleteAccess {
	public function __construct(
		private AppSettings $settings,
		private IGroupManager $groups,
	) {
	}

	public function allows(?IUser $user): bool {
		if ($user === null || !$this->settings->isEnabled(AppSettings::FEATURE_DELETE)) {
			return false;
		}
		$allowed = $this->settings->deleteGroups();
		return $allowed !== [] && array_intersect($allowed, $this->groups->getUserGroupIds($user)) !== [];
	}
}
