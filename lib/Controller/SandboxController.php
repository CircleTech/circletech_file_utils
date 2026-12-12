<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Controller;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Sandbox\SandboxTag;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Kraken's Sandbox tag: Kraken writes its id at each sync, the settings page shows it. Administrators only (no
 * attribute lowers that).
 */
class SandboxController extends OCSController {
	public function __construct(
		IRequest $request,
		private SandboxTag $sandbox,
		private IL10N $l,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[ApiRoute(verb: 'GET', url: '/api/v1/sandbox')]
	public function getSandbox(): DataResponse {
		return new DataResponse($this->sandbox->toArray());
	}

	/**
	 * Stores the Sandbox tag's id. "tagId" is read from the request as it came, a JSON integer, not through a typed
	 * parameter, which Nextcloud would cast ("12abc" would become 12). The same id again changes nothing. A tag that a
	 * folder rule uses is refused with 409 and stored nowhere: a rule on it would make folders Sandboxes, and Kraken
	 * never honours a tag refused here.
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/v1/sandbox')]
	public function setSandbox(): DataResponse {
		$id = $this->request->getParams()['tagId'] ?? null;
		if (!is_int($id) || $id < 1 || $id > SandboxTag::ID_MAX) {
			// TRANSLATORS: an error of the API; "tagId" is a name in the request, not translated; %s is a number
			throw new OCSBadRequestException($this->l->t('"tagId" must be a whole number from 1 to %s.', [(string)SandboxTag::ID_MAX]));
		}
		if (!$this->sandbox->tagExists($id)) {
			// TRANSLATORS: an error of the API: no tag in Nextcloud has the id given
			throw new OCSNotFoundException($this->l->t('No such tag.'));
		}
		$rule = $this->sandbox->ruleOn($id);
		if ($rule !== null) {
			return new DataResponse([
				'reason' => 'rule_uses_tag',
				'ruleId' => $rule->getId(),
				'ruleName' => $rule->getName(),
				// TRANSLATORS: an error of the API, shown to the administrator of Kraken; %s is the name of a folder rule
				'message' => $this->l->t('The folder rule "%s" uses this tag, so it cannot be the Sandbox tag.', [$rule->getName()]),
			], Http::STATUS_CONFLICT);
		}
		$old = $this->sandbox->state();
		$this->sandbox->set($id);
		if ($old['tagId'] !== $id) {
			$this->logger->warning('{by} set the Sandbox tag from {old} to tag {new}', [
				'app' => Application::APP_ID,
				'by' => $this->userSession->getUser()?->getUID() ?? '',
				'old' => self::describe($old),
				'new' => $id,
			]);
		}
		return new DataResponse($this->sandbox->toArray());
	}

	/** Removes the stored id, as when Kraken removes this server; no folder is a Sandbox here from then on. */
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/sandbox')]
	public function deleteSandbox(): DataResponse {
		$old = $this->sandbox->state();
		$this->sandbox->delete();
		if ($old['state'] !== SandboxTag::NONE) {
			$this->logger->warning('{by} removed the Sandbox tag, which was {old}', [
				'app' => Application::APP_ID,
				'by' => $this->userSession->getUser()?->getUID() ?? '',
				'old' => self::describe($old),
			]);
		}
		return new DataResponse($this->sandbox->toArray());
	}

	/** @param array{state: string, tagId: ?int, tagName: ?string, stored: ?string} $state */
	private static function describe(array $state): string {
		return match ($state['state']) {
			SandboxTag::NONE => 'none',
			SandboxTag::INVALID => '"' . $state['stored'] . '" (not a tag id)',
			default => 'tag ' . $state['tagId'],
		};
	}
}
