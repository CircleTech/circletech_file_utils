<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils;

use OCA\CircleTechFileUtils\Compose\ComposePlugin;
use OCA\CircleTechFileUtils\Compose\Manifest;
use OCA\CircleTechFileUtils\Controller\HashController;
use OCA\CircleTechFileUtils\Controller\TailsController;
use OCA\CircleTechFileUtils\Delete\DeleteAccess;
use OCA\CircleTechFileUtils\Delete\DeleteWithVersions;
use OCA\CircleTechFileUtils\Hash\RangeHasher;
use OCA\CircleTechFileUtils\Inventory\InventoryRequest;
use OCA\CircleTechFileUtils\Inventory\TreeReader;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\Capabilities\ICapability;
use OCP\IGroupManager;
use OCP\IUserSession;

/** Tells clients which features this server offers, and their limits. Absent features are switched off. */
class Capabilities implements ICapability {
	public function __construct(
		private AppSettings $settings,
		private DeleteAccess $deleteAccess,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
	) {
	}

	/** @return array{circletech_file_utils: array<string, mixed>} */
	public function getCapabilities(): array {
		// sandbox: GET, PUT and DELETE /api/v1/sandbox, Kraken's Sandbox tag (0.7.0); no switch, so always offered
		$caps = ['version' => 1, 'sandbox' => ['version' => 1]];
		if ($this->settings->isEnabled(AppSettings::FEATURE_FILTER)) {
			// rule_switch: the rules API takes and gives "enabled", and has PUT /rules/{id}/enabled (0.5.0);
			// report_delete: GET /violations/summary and POST /violations/delete (0.6.0)
			$caps['folder_filter'] = ['version' => 1, 'exempt_accounts' => true, 'rule_switch' => true, 'report_delete' => true];
		}
		if ($this->settings->isEnabled(AppSettings::FEATURE_TAILS)) {
			$caps['tails'] = [
				'version' => 1,
				'max_files' => TailsController::MAX_FILES,
				'max_tail_bytes' => TailsController::MAX_TAIL_BYTES,
				'max_answer_bytes' => TailsController::MAX_ANSWER_BYTES,
				'max_ids' => TailsController::MAX_FILES,
				'max_seconds' => TailsController::MAX_SECONDS,
			];
		}
		if ($this->settings->isEnabled(AppSettings::FEATURE_HASH)) {
			$caps['range_hash'] = [
				'version' => 1,
				'algorithms' => RangeHasher::ALGORITHMS,
				'max_seconds' => HashController::MAX_SECONDS,
			];
		}
		if ($this->settings->isEnabled(AppSettings::FEATURE_COMPOSE)) {
			$caps['compose'] = [
				'version' => 1,
				'content_type' => ComposePlugin::CONTENT_TYPE,
				'max_upload_bytes' => ComposePlugin::MAX_BODY_BYTES,
				'max_ranges' => Manifest::MAX_RANGES,
			];
		}
		// only for a user who may use it: the groups are the administrator's choice
		if ($this->deleteAccess->allows($this->userSession->getUser())) {
			$caps['delete_with_versions'] = [
				'version' => 1,
				'max_seconds' => DeleteWithVersions::MAX_SECONDS,
			];
		}
		// only for an administrator: the route refuses anyone else
		$user = $this->userSession->getUser();
		if ($user !== null && $this->settings->isEnabled(AppSettings::FEATURE_INVENTORY) && $this->groupManager->isAdmin($user->getUID())) {
			$caps['inventory'] = [
				'version' => InventoryRequest::VERSION,
				'max_items' => TreeReader::MAX_ITEMS,
				'max_seconds' => TreeReader::MAX_SECONDS,
			];
		}
		return ['circletech_file_utils' => $caps];
	}
}
