<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Controller;

use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Capabilities;
use OCA\CircleTechFileUtils\Filter\RuleList;
use OCA\CircleTechFileUtils\Inventory\BadInventoryRequest;
use OCA\CircleTechFileUtils\Inventory\FailureLog;
use OCA\CircleTechFileUtils\Inventory\Fingerprint;
use OCA\CircleTechFileUtils\Inventory\GroupFoldersReader;
use OCA\CircleTechFileUtils\Inventory\InventoryRequest;
use OCA\CircleTechFileUtils\Inventory\SandboxReader;
use OCA\CircleTechFileUtils\Inventory\TeamsReader;
use OCA\CircleTechFileUtils\Inventory\TreeReader;
use OCA\CircleTechFileUtils\Inventory\Unsupported;
use OCA\CircleTechFileUtils\Inventory\UsersReader;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The inventory: what a management server reads regularly from Nextcloud, in one request instead of one per account, Team
 * and folder. Administrators only (no attribute lowers that). It only reads, and is a POST because of its body.
 */
class InventoryController extends OCSController {
	public function __construct(
		IRequest $request,
		private AppSettings $settings,
		private Capabilities $capabilities,
		private IUserSession $userSession,
		private UsersReader $users,
		private TeamsReader $teams,
		private GroupFoldersReader $groupFolders,
		private RuleList $rules,
		private SandboxReader $sandbox,
		private TreeReader $trees,
		private FailureLog $failures,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * The parts the body names (InventoryRequest). A part that cannot be read is answered as {"error": {"reason",
	 * "message"}}, and the others are answered all the same. The answer holds personal data and file names: none of it
	 * may get into the log or into an error's text.
	 */
	#[ApiRoute(verb: 'POST', url: '/api/v1/inventory')]
	public function read(): DataResponse {
		if (!$this->settings->isEnabled(AppSettings::FEATURE_INVENTORY)) {
			return (new DataResponse(['error' => 'off', 'message' => $this->l->t('The administrator has switched the Inventory off.')], Http::STATUS_FORBIDDEN))
				->addHeader(AppSettings::OFF_HEADER, AppSettings::OFF_VALUE);
		}
		if ($this->request->getFormat() !== 'json') {
			// XML, Nextcloud's default, would drop the objects of the answer, such as a folder's groups, without a word
			// (NC:lib/private/AppFramework/OCS/BaseResponse.php:122-124)
			return new DataResponse(['reason' => 'format', 'message' => 'The inventory is answered as JSON only: send "Accept: application/json".'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$wanted = InventoryRequest::parse($this->request->getParams());
		} catch (BadInventoryRequest $e) {
			return new DataResponse(['reason' => $e->reason, 'message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		$userId = $this->userSession->getUser()?->getUID() ?? '';
		// Teams last: no session of the Teams app may be open while the caller's folders are set up (TeamsReader)
		$readers = [
			InventoryRequest::GROUP_FOLDERS => fn (): array => $this->groupFolders->available()
				? ['available' => true, 'items' => $this->groupFolders->read($userId)] : ['available' => false],
			InventoryRequest::RULES => fn (): array => $this->settings->isEnabled(AppSettings::FEATURE_FILTER)
				? ['off' => false, 'items' => $this->rules->all()['rules']] : ['off' => true],
			InventoryRequest::SANDBOX => fn (): array => $this->sandbox->read($userId, $wanted->sandboxTagId),
			InventoryRequest::TREES => fn (): array => $this->trees->read($userId, $wanted->trees),
			InventoryRequest::USERS => function () use ($wanted): array {
				$read = $this->users->read();
				return self::compared($wanted, InventoryRequest::USERS, $read['items'], true) + ['lastLogins' => (object)$read['lastLogins']];
			},
			InventoryRequest::TEAMS => function () use ($wanted): array {
				$read = $this->teams->read();
				return self::compared($wanted, InventoryRequest::TEAMS, $read['items'], $read['whole']);
			},
		];
		$parts = [];
		foreach ($readers as $part => $reader) {
			if ($wanted->wants($part)) {
				$parts[$part] = $this->guarded($part, $reader);
			}
		}
		$answer = ['version' => InventoryRequest::VERSION, 'capability' => $this->capabilities->getCapabilities()[Application::APP_ID]];
		foreach (InventoryRequest::PARTS as $part) {
			if (isset($parts[$part])) {
				$answer[$part] = $parts[$part];
			}
		}
		return new DataResponse($answer);
	}

	/**
	 * The part with its fingerprint, without the items when the client has them.
	 *
	 * @param list<array<string, mixed>> $items
	 * @param bool $whole false: something in it could not be read, so it gets no fingerprint and is sent until it can be
	 * @return array<string, mixed>
	 */
	private static function compared(InventoryRequest $wanted, string $part, array $items, bool $whole): array {
		if (!$whole) {
			return ['unchanged' => false, 'matched' => false, 'items' => $items];
		}
		$fingerprint = Fingerprint::of($part, $items);
		$matched = hash_equals($fingerprint, $wanted->known[$part] ?? '');
		if ($matched && !in_array($part, $wanted->full, true)) {
			return ['fingerprint' => $fingerprint, 'unchanged' => true];
		}
		return ['fingerprint' => $fingerprint, 'unchanged' => false, 'matched' => $matched, 'items' => $items];
	}

	/**
	 * @param \Closure(): array<array-key, mixed> $reader
	 * @return array<array-key, mixed>
	 */
	private function guarded(string $part, \Closure $reader): array {
		try {
			return $reader();
		} catch (Unsupported $e) {
			if ($e->reason === Unsupported::NO_TEAMS_APP) {
				return self::error($e->reason, 'The Teams app is not enabled on this server.');
			}
			$this->failures->note('the part "' . $part . '"', $e, $e->getMessage());
		} catch (\Error $e) {
			// a class or a method of another app that is not as this app knows it
			$this->failures->note('the part "' . $part . '"', $e);
		} catch (\Exception $e) {
			$this->failures->note('the part "' . $part . '"', $e);
			return self::error('failed', 'This part could not be read; the Nextcloud log says where it failed.');
		}
		return self::error(Unsupported::UNSUPPORTED, 'This version of the app cannot read this part on this server.');
	}

	/** @return array{error: array{reason: string, message: string}} */
	private static function error(string $reason, string $message): array {
		return ['error' => ['reason' => $reason, 'message' => $message]];
	}
}
