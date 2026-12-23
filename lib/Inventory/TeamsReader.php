<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Inventory;

use OCP\App\IAppManager;

/**
 * Every Team that the Teams app's admin route circles/all lists without its filters for personal and hidden Teams, with
 * its direct members (read in Nextcloud 35.0.3: NC:apps/circles/lib/Controller/AdminController.php:246-273, 456-465).
 *
 * The Teams app keeps one session for the whole request, and Team Folders uses it too: call this after everything that
 * touches files, or the caller's mounts could hold folders it does not reach.
 */
class TeamsReader {
	public function __construct(
		private IAppManager $apps,
	) {
	}

	/**
	 * @return array{items: list<array<string, mixed>>, whole: bool} whole: false when the members of a Team could not be read
	 * @throws Unsupported
	 */
	public function read(): array {
		if (!$this->apps->isEnabledForAnyone('circles')) {
			throw new Unsupported('the Teams app is not enabled', Unsupported::NO_TEAMS_APP);
		}
		$manager = OtherApp::service('OCA\Circles\CirclesManager');
		$probe = OtherApp::create('OCA\Circles\Model\Probes\CircleProbe');
		foreach (['Personal' => false, 'Single' => true, 'System' => true, 'Hidden' => false, 'Backend' => true] as $kind => $leftOut) {
			OtherApp::call($probe, 'filter' . $kind . 'Circles', $leftOut);
		}
		$teams = OtherApp::service('OCA\Circles\Service\CircleService');
		$members = OtherApp::service('OCA\Circles\Db\MemberRequest');
		$items = [];
		$whole = true;
		OtherApp::call($manager, 'startSuperSession');
		try {
			foreach (OtherApp::array(OtherApp::call($teams, 'getAllCircles', $probe), 'the list of Teams') as $team) {
				$id = OtherApp::string(OtherApp::call($team, 'getSingleId'), 'a Team\'s id');
				$item = [
					'id' => $id,
					'displayName' => OtherApp::string(OtherApp::call($team, 'getDisplayName'), 'a Team\'s name'),
					'ownerUserId' => OtherApp::call($team, 'hasOwner') === true
						? OtherApp::string(OtherApp::call(OtherApp::call($team, 'getOwner'), 'getUserId'), 'an owner\'s id') : null,
					'creation' => OtherApp::int(OtherApp::call($team, 'getCreation'), 'a Team\'s creation time'),
				];
				try {
					$item['members'] = $this->members($members, $id);
				} catch (Unsupported $e) {
					throw $e;
				} catch (\Exception) {
					$item['membersError'] = 'The members of this Team could not be read.';
					$whole = false;
				}
				$items[] = $item;
			}
		} finally {
			OtherApp::call($manager, 'stopSession');
		}
		usort($items, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
		return ['items' => $items, 'whole' => $whole];
	}

	/** @return list<array{userType: int, status: string, userId: string, local: bool, singleId: string}> */
	private function members(object $request, string $teamId): array {
		$out = [];
		foreach (OtherApp::array(OtherApp::call($request, 'getMembers', $teamId), 'the list of members') as $member) {
			$out[] = [
				'userType' => OtherApp::int(OtherApp::call($member, 'getUserType'), 'a member\'s type'),
				'status' => OtherApp::string(OtherApp::call($member, 'getStatus'), 'a member\'s status'),
				'userId' => OtherApp::string(OtherApp::call($member, 'getUserId'), 'a member\'s user id'),
				'local' => OtherApp::bool(OtherApp::call($member, 'isLocal'), 'whether a member is local'),
				'singleId' => OtherApp::string(OtherApp::call($member, 'getSingleId'), 'a member\'s id'),
			];
		}
		usort($out, static fn (array $a, array $b): int => strcmp($a['singleId'], $b['singleId']) ?: strcmp($a['userId'], $b['userId']));
		return $out;
	}
}
