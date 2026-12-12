<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Settings;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Filter\Gate;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Settings\ISettings;
use OCP\Util;

/** The administration page: switches, folder rules and the reports. The page talks to AdminController. */
class Admin implements ISettings {
	public function __construct(
		private IURLGenerator $urlGenerator,
		private IAppManager $appManager,
		private IFactory $l10nFactory,
	) {
	}

	public function getForm(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'admin');
		Util::addStyle(Application::APP_ID, 'admin');
		return new TemplateResponse(Application::APP_ID, 'admin', [
			'ocsBase' => $this->urlGenerator->getWebroot() . '/ocs/v2.php/apps/' . Application::APP_ID . '/api/v1',
			'filesLabels' => $this->filesLabels(),
			'treeMaxFiles' => Gate::TREE_MAX_FILES,
			'treeMaxContentFiles' => Gate::TREE_MAX_CONTENT_FILES,
			'treeMaxSeconds' => Gate::TREE_MAX_SECONDS,
		], '');
	}

	/**
	 * The words of the Files page that tags a folder, in the administrator's language, taken from the app that shows
	 * them, so that the page's how-to names what the administrator sees there. Empty when that app is off.
	 *
	 * @return array<string, string>
	 */
	private function filesLabels(): array {
		if (!$this->appManager->isEnabledForUser('systemtags')) {
			return [];
		}
		$l = $this->l10nFactory->get('systemtags');
		// "{displayName}" is filled in by the page with the rule's tag
		return [
			'manage' => $l->t('Manage tags'), // l10n-other-app: systemtags
			'apply' => $l->t('Apply'), // l10n-other-app: systemtags
			'filter' => $l->t('Tags'), // l10n-other-app: systemtags
			'restricted' => $l->t('{displayName} (restricted)'), // l10n-other-app: systemtags
		];
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}
}
