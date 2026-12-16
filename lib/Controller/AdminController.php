<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Controller;

use OC\Files\Cache\Storage;
use OCA\CircleTechFileUtils\AppInfo\Application;
use OCA\CircleTechFileUtils\Check\FileKinds;
use OCA\CircleTechFileUtils\Check\Judge;
use OCA\CircleTechFileUtils\Check\TypeList;
use OCA\CircleTechFileUtils\Db\Rule;
use OCA\CircleTechFileUtils\Db\RuleMapper;
use OCA\CircleTechFileUtils\Db\ViolationMapper;
use OCA\CircleTechFileUtils\Filter\ActiveRule;
use OCA\CircleTechFileUtils\Filter\FolderMarks;
use OCA\CircleTechFileUtils\Filter\KindLabels;
use OCA\CircleTechFileUtils\Filter\RuleRepository;
use OCA\CircleTechFileUtils\Sandbox\SandboxTag;
use OCA\CircleTechFileUtils\Settings\AppSettings;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagAlreadyExistsException;
use OCP\SystemTag\TagNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * The admin settings page's API. Administrators only (no attribute lowers that).
 *
 * A rule reaches folders through a restricted system tag: visible to users, assignable by administrators only. Never
 * through Kraken's Sandbox tag (SandboxTag): a rule on it would make folders Sandboxes, which Kraken may empty past
 * the trash, or stop them being ones; so no rule takes it, and a rule that got it before it was stored can no longer
 * put it on a folder or take it off (409, "reason": "sandbox_tag").
 */
class AdminController extends OCSController {
	/** At most this many tagged folders are listed under a rule; the rest are counted. */
	private const FOLDERS_SHOWN = 500;
	/** The tagged ids read for a rule's list; beyond this the count says "more than". */
	private const FOLDERS_READ = 1000;
	/** At most this many entries of a folder are listed in its preview; the rest are counted. */
	private const PREVIEW_SHOWN = 500;
	/** At most this many accounts on a rule's exempt list. */
	private const MAX_EXEMPT = 50;
	/** At most this many administrators offered on the page. */
	private const ADMINS_SHOWN = 200;
	/** At most this many reports deleted by their ids in one request (a page of the list holds 50). */
	private const MAX_DELETE_IDS = 200;
	/** The storage of a folder shared from another server (files_sharing), named so the app works without that app. */
	private const FEDERATED_SHARE_STORAGE = 'OCA\\Files_Sharing\\External\\Storage';

	public function __construct(
		IRequest $request,
		private RuleMapper $rules,
		private ViolationMapper $violations,
		private RuleRepository $repository,
		private AppSettings $settings,
		private ISystemTagManager $tags,
		private ISystemTagObjectMapper $tagMapper,
		private IRootFolder $rootFolder,
		private ITimeFactory $time,
		private IL10N $l,
		private IUserSession $userSession,
		private IUserManager $userManager,
		private IFileAccess $fileAccess,
		private IURLGenerator $urlGenerator,
		private IGroupManager $groupManager,
		private LoggerInterface $logger,
		private SandboxTag $sandbox,
		private FolderMarks $marks,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[ApiRoute(verb: 'GET', url: '/api/v1/kinds')]
	public function kinds(): DataResponse {
		$kinds = [];
		foreach (FileKinds::KINDS as $id => $def) {
			$kinds[] = [
				'id' => $id,
				'label' => KindLabels::label($this->l, $id),
				'group' => $def['group'],
				'groupLabel' => KindLabels::group($this->l, $def['group']),
				'extensions' => $def['extensions'],
			];
		}
		return new DataResponse(['kinds' => $kinds, 'alwaysAllowed' => TypeList::DEFAULT_ALWAYS_ALLOWED]);
	}

	/**
	 * The rules, each with the files and folders that carry its tag: "folders" (at most FOLDERS_SHOWN, each as
	 * describeTagged() gives it), "foldersMore" (how many more), "foldersMoreAtLeast" (true: at least that many),
	 * "tagMissing" (true: the rule's tag was deleted in Nextcloud, so the rule covers no folder),
	 * "exemptAccountDetails" (the exempt accounts as exemptDetails() gives them), "createdByName" and "updatedByName"
	 * (the display names of "createdBy" and "updatedBy"; "" when the field is null or the account was deleted, also
	 * when an account later took the same id),
	 * "reports" (how many reports the rule has within the age limit),
	 * "mark" and "markWhy" (the mark the rule gives its folders in Files, and why, as FolderMarks::forRule() gives them).
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v1/rules')]
	public function listRules(): DataResponse {
		$files = $this->adminFiles();
		$reports = $this->violations->countByRule($this->keptSince());
		$out = [];
		$existing = [];
		foreach ($this->rules->findAll() as $rule) {
			$existing[$rule->getId()] = true;
			$data = $this->ruleData($rule);
			$data['reports'] = $reports[$rule->getId()] ?? 0;
			$data['tagName'] = $this->tagName($rule->getTagId());
			$data['sandboxTag'] = $this->sandbox->guards($rule->getTagId());
			try {
				$ids = $this->tagMapper->getObjectIdsForTags((string)$rule->getTagId(), 'files', self::FOLDERS_READ + 1);
				$data['tagMissing'] = false;
			} catch (TagNotFoundException) {
				$ids = [];
				$data['tagMissing'] = true;
			}
			$data['folders'] = array_map(fn ($id): array => $this->describeTagged((int)$id, $files), array_slice($ids, 0, self::FOLDERS_SHOWN));
			$data['foldersMore'] = max(0, min(count($ids), self::FOLDERS_READ) - self::FOLDERS_SHOWN);
			$data['foldersMoreAtLeast'] = count($ids) > self::FOLDERS_READ;
			$data['exemptAccountDetails'] = $this->exemptDetails($rule->exemptAccountList());
			try {
				$mark = FolderMarks::forRule($rule->isEnabled(), $rule->isEnforced(), $rule->typeList(), $this->marks->tagRestricted($rule->getTagId()));
			} catch (\InvalidArgumentException) {
				// a stored list the filter cannot read either: the rule judges nothing, so no mark
				$mark = ['mark' => null, 'why' => null];
			}
			$data['mark'] = $mark['mark'];
			$data['markWhy'] = $mark['why'];
			$out[] = $data;
		}
		// rules deleted since, whose reports are kept: the list of reports can be filtered by them too
		$deletedRules = [];
		foreach ($reports as $ruleId => $count) {
			if (!isset($existing[$ruleId])) {
				$deletedRules[] = ['id' => $ruleId, 'name' => $this->violations->newestRuleName($ruleId) ?? '', 'reports' => $count];
			}
		}
		return new DataResponse(['rules' => $out, 'deletedRules' => $deletedRules]);
	}

	/**
	 * @param list<string> $kinds
	 * @param list<string> $extensions
	 * @param list<string>|null $alwaysAllowed null: the default list
	 * @param string|null $mode required: "enforce" or "report"
	 * @param mixed $exemptAccounts a list of administrators' user ids whose writes the rule does not judge; null: none
	 *                              (mixed: Nextcloud answers a wrongly typed parameter declared after the first line of
	 *                              the signature with a 500, NC:lib/private/AppFramework/Http/Dispatcher.php:199-205)
	 * @param mixed $enabled true or false; null: true (a new rule is switched on unless asked otherwise)
	 */
	#[ApiRoute(verb: 'POST', url: '/api/v1/rules')]
	public function createRule(string $name, string $list, array $kinds = [], array $extensions = [], bool $contentCheck = true,
		bool $refuseCannotTell = false, ?array $alwaysAllowed = null, ?string $mode = null, ?int $tagId = null, ?string $tagName = null,
		mixed $exemptAccounts = null, mixed $enabled = null): DataResponse {
		$on = $this->enabledParam($enabled) ?? true;
		$rule = new Rule();
		$this->fill($rule, $name, $list, $kinds, $extensions, $contentCheck, $refuseCannotTell, $alwaysAllowed, $mode ?? '');
		$exempt = $this->exemptAccounts($exemptAccounts ?? [], []);
		$rule->setExemptAccounts($exempt === [] ? null : json_encode($exempt));
		// the stored Sandbox tag is refused with 409 before the tag's own checks, which answer 400 while it is not
		// restricted; by name as by id, as Nextcloud compares tag names
		$guarded = $tagId !== null ? $this->sandbox->guards($tagId) : $this->sandbox->guardsName($tagName ?? $name);
		$tag = $guarded ? null : $this->ruleTag($tagId, $tagName ?? $name);
		if ($tag === null || $this->sandbox->guards((int)$tag->getId())) {
			// TRANSLATORS: an error when a folder rule is created; Kraken is an administration tool; a Sandbox is a Team folder for training whose contents get deleted
			return $this->sandboxRefusal($this->l->t('This is the Sandbox tag: no folder rule may use it.'));
		}
		foreach ($this->rules->findAll() as $other) {
			if ($other->getTagId() === (int)$tag->getId()) {
				throw new OCSBadRequestException($this->l->t('Another rule already uses this tag.'));
			}
		}
		$by = $this->userSession->getUser()?->getUID();
		$rule->setTagId((int)$tag->getId());
		$rule->setEnabled($on ? 1 : 0);
		$rule->setCreatedAt($this->time->getTime());
		$rule->setUpdatedAt($this->time->getTime());
		$rule->setCreatedBy($by);
		$rule->setCreatedByGone(0);
		$rule->changedBy($by);
		$rule = $this->rules->insert($rule);
		$this->repository->invalidate();
		$this->logExemptChange($rule, [], $exempt, $by ?? '');
		return new DataResponse($this->ruleData($rule), Http::STATUS_CREATED);
	}

	/**
	 * Replaces the rule's settings: every setting is given, so that a change never resets one that was left out.
	 * "alwaysAllowed" is given too, as null for the default list. "exemptAccounts" is the exception: left out or
	 * null, the list stays as it is (a client written before it existed resets nothing); [] clears it. "enabled" too:
	 * left out or null, the rule stays switched on or off.
	 *
	 * @param list<string>|null $kinds
	 * @param list<string>|null $extensions
	 * @param list<string>|null $alwaysAllowed null: the default list
	 * @param mixed $exemptAccounts a list of user ids; null: unchanged (mixed: as for createRule)
	 * @param mixed $enabled true or false; null: unchanged
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/v1/rules/{id}')]
	public function updateRule(int $id, string $name, string $list, ?array $kinds = null, ?array $extensions = null, ?bool $contentCheck = null,
		?bool $refuseCannotTell = null, ?array $alwaysAllowed = null, ?string $mode = null, mixed $exemptAccounts = null,
		mixed $enabled = null): DataResponse {
		if ($kinds === null || $extensions === null || $contentCheck === null || $refuseCannotTell === null || $mode === null
			|| !array_key_exists('alwaysAllowed', $this->request->getParams())) {
			throw new OCSBadRequestException($this->l->t('A change of a rule must give all of its settings.'));
		}
		$on = $this->enabledParam($enabled);
		$rule = $this->findRule($id);
		$modeBefore = $rule->getMode();
		$this->fill($rule, $name, $list, $kinds, $extensions, $contentCheck, $refuseCannotTell, $alwaysAllowed, $mode);
		$before = $rule->exemptAccountList();
		$after = $exemptAccounts === null ? $before : $this->exemptAccounts($exemptAccounts, $before);
		if ($after !== $before) {
			$rule->setExemptAccounts($after === [] ? null : json_encode($after));
		}
		$wasOn = $rule->isEnabled();
		if ($on !== null) {
			$rule->setEnabled($on ? 1 : 0);
		}
		$by = $this->userSession->getUser()?->getUID();
		$rule->setUpdatedAt($this->time->getTime());
		$rule->changedBy($by);
		$this->rules->update($rule);
		$this->repository->invalidate();
		$this->logExemptChange($rule, $before, $after, $by ?? '');
		$this->logSwitch($rule, $wasOn, $by ?? '');
		if ($rule->getMode() !== $modeBefore) {
			$this->logger->warning('The folder rule "{rule}" (id {id}) was changed by {by} from "{before}" to "{after}"', [
				'app' => Application::APP_ID,
				'rule' => $rule->getName(),
				'id' => $rule->getId(),
				'by' => $by ?? '',
				'before' => self::modeWords($modeBefore),
				'after' => self::modeWords($rule->getMode()),
			]);
		}
		return new DataResponse($this->ruleData($rule));
	}

	/**
	 * Switches the rule on or off, nothing else: an administrator's switch never undoes what another one changed in
	 * the rule meanwhile. Already in that state: nothing changes and nothing is logged.
	 *
	 * @param mixed $enabled true or false (mixed: as for createRule)
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/v1/rules/{id}/enabled')]
	public function setRuleEnabled(int $id, mixed $enabled = null): DataResponse {
		$on = $this->enabledParam($enabled);
		if ($on === null) {
			throw new OCSBadRequestException($this->l->t('Give "enabled" as true or false.'));
		}
		$rule = $this->findRule($id);
		$wasOn = $rule->isEnabled();
		if ($wasOn !== $on) {
			$by = $this->userSession->getUser()?->getUID();
			$rule->setEnabled($on ? 1 : 0);
			$rule->setUpdatedAt($this->time->getTime());
			$rule->changedBy($by);
			$this->rules->update($rule);
			$this->repository->invalidate();
			$this->logSwitch($rule, $wasOn, $by ?? '');
		}
		return new DataResponse($this->ruleData($rule));
	}

	/**
	 * The members of the group "admin", for the page's choice of exempt accounts: "administrators" as [{id, name}]
	 * sorted by name, at most ADMINS_SHOWN of them, and "more": true when the group has more. An administrator by a
	 * user backend outside that group is not listed, but a rule accepts it by its id.
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v1/administrators')]
	public function administrators(): DataResponse {
		$users = $this->groupManager->get('admin')?->searchUsers('', self::ADMINS_SHOWN + 1) ?? [];
		$list = array_map(static fn (IUser $u): array => ['id' => $u->getUID(), 'name' => $u->getDisplayName()], array_slice(array_values($users), 0, self::ADMINS_SHOWN));
		usort($list, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
		return new DataResponse(['administrators' => $list, 'more' => count($users) > self::ADMINS_SHOWN]);
	}

	/** Deletes the rule; its tag stays on the folders, without effect, until the administrator removes it. */
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/rules/{id}')]
	public function deleteRule(int $id): DataResponse {
		$rule = $this->findRule($id);
		// the tag as the administrator knows it, by its name
		$tagName = $this->tagName($rule->getTagId());
		$this->rules->delete($rule);
		$this->repository->invalidate();
		// with the rule, its folders take any file; a new rule on the same tag covers them again
		$this->logger->warning('The folder rule "{rule}" (id {id}, {state}, "{mode}", {tag}) was deleted by {by}', [
			'app' => Application::APP_ID,
			'rule' => $rule->getName(),
			'id' => $rule->getId(),
			'state' => $rule->isEnabled() ? 'switched on' : 'switched off',
			'mode' => self::modeWords($rule->getMode()),
			'tag' => $tagName !== '' ? 'tag "' . $tagName . '"' : 'its tag deleted in Nextcloud',
			'by' => $this->userSession->getUser()?->getUID() ?? '',
		]);
		return new DataResponse([]);
	}

	/**
	 * Puts the rule's tag on a folder the administrator chose in their own Files, given by its path there:
	 * "/Projects/2026". A folder shared with the administrator is tagged where its owner keeps it, so the rule
	 * covers it for everyone. Not the whole of their Files: a rule there would cover everything they have. Not a
	 * folder shared from another server: it is stored there, so the storage check never sees its writes, and a rule
	 * would judge only what is written to it through this server's WebDAV (FilterPlugin), uploads by name only.
	 * The folder may be given by its file id instead ("fileId", Nextcloud's oc:fileid), which survives a rename;
	 * exactly one of the two.
	 */
	#[ApiRoute(verb: 'POST', url: '/api/v1/rules/{id}/folders')]
	public function addFolder(int $id, ?string $path = null, ?int $fileId = null): DataResponse {
		$rule = $this->findRule($id);
		if ($this->sandbox->guards($rule->getTagId())) {
			return $this->sandboxRefusal($this->sandboxRuleMessage());
		}
		if (($path === null) === ($fileId === null)) {
			throw new OCSBadRequestException($this->l->t('Give the folder either by its path or by its file id.'));
		}
		$files = $this->adminFiles();
		if ($fileId !== null) {
			$node = $files === null ? null : $this->nodeInFiles($files, $fileId);
		} else {
			try {
				$node = $files?->get(trim($path, '/'));
			} catch (NotFoundException|NotPermittedException|InvalidPathException) {
				$node = null;
			}
		}
		if ($node === null) {
			throw new OCSNotFoundException($this->l->t('This folder is not in your files.'));
		}
		// also "", ".", "./" and the like, which name the same folder
		if ($node->getId() === $files->getId()) {
			throw new OCSBadRequestException($this->l->t('This page does not put a rule on the whole of your files. Choose a folder inside them.'));
		}
		if (!$node instanceof Folder) {
			throw new OCSBadRequestException($this->l->t('A rule can only be put on a folder.'));
		}
		if ($node->getStorage()->instanceOfStorage(self::FEDERATED_SHARE_STORAGE)) {
			throw new OCSBadRequestException($this->l->t('This folder is shared from another server, which stores it. A rule here would judge only what is written to it through this server, and uploads by their names only. Choose a folder that this server stores.'));
		}
		try {
			$this->tagMapper->assignTags((string)$node->getId(), 'files', [(string)$rule->getTagId()]);
		} catch (TagNotFoundException) {
			throw new OCSNotFoundException($this->l->t('The rule\'s tag was deleted in Nextcloud.'));
		}
		$this->repository->invalidate();
		return new DataResponse($this->describeTagged($node->getId(), $files));
	}

	/**
	 * The files and folders directly in a folder that carries the rule, each file marked when its name breaks the
	 * rule: what an upload under that name would meet now. Names only; nothing is reported. Only for a folder the
	 * administrator can open in their own Files, as on the Files page.
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v1/rules/{id}/folders/{fileId}/preview')]
	public function preview(int $id, int $fileId): DataResponse {
		$rule = $this->findRule($id);
		try {
			$tagged = $this->tagMapper->haveTag([(string)$fileId], 'files', (string)$rule->getTagId(), true);
		} catch (TagNotFoundException) {
			$tagged = false;
		}
		if (!$tagged) {
			throw new OCSNotFoundException($this->l->t('This folder does not carry the rule.'));
		}
		$files = $this->adminFiles();
		$folder = $files === null ? null : $this->nodeInFiles($files, $fileId);
		if (!$folder instanceof Folder) {
			throw new OCSNotFoundException($this->l->t('You cannot open this folder in your files.'));
		}
		$active = ActiveRule::fromArray($rule->jsonSerialize());
		$judged = $active !== null && $this->settings->isEnabled(AppSettings::FEATURE_FILTER);
		$entries = [];
		foreach ($folder->getDirectoryListing() as $child) {
			$isFolder = $child instanceof Folder;
			$entries[] = [
				'name' => $child->getName(),
				'isFolder' => $isFolder,
				'size' => $isFolder ? null : $child->getSize(),
				'mtime' => $child->getMTime(),
				'breaks' => $judged && !$isFolder && !Judge::byName($active->types, $child->getName())->allowed,
			];
		}
		// folders first, then by name as people sort names ("file 2" before "file 10")
		usort($entries, static fn (array $a, array $b): int => $a['isFolder'] !== $b['isFolder'] ? ($a['isFolder'] ? -1 : 1) : strnatcasecmp($a['name'], $b['name']));
		return new DataResponse([
			'path' => $files->getRelativePath($folder->getPath()) ?? $folder->getName(),
			'link' => $this->urlGenerator->linkToRoute('files.View.showFile', ['fileid' => $fileId]),
			'judged' => $judged,
			'enforced' => $active?->enforced ?? false,
			// switched off: the marks say what the rule would refuse or report once it is switched on
			'enabled' => $rule->isEnabled(),
			'entries' => array_slice($entries, 0, self::PREVIEW_SHOWN),
			'more' => max(0, count($entries) - self::PREVIEW_SHOWN),
		]);
	}

	#[ApiRoute(verb: 'DELETE', url: '/api/v1/rules/{id}/folders/{fileId}')]
	public function removeFolder(int $id, int $fileId): DataResponse {
		$rule = $this->findRule($id);
		if ($this->sandbox->guards($rule->getTagId())) {
			return $this->sandboxRefusal($this->sandboxRuleMessage());
		}
		try {
			$this->tagMapper->unassignTags((string)$fileId, 'files', [(string)$rule->getTagId()]);
		} catch (TagNotFoundException) {
			// the tag was deleted in Nextcloud, and with it every folder's tag
		}
		$this->repository->invalidate();
		return new DataResponse([]);
	}

	/** @param int|null $before Unix seconds: only reports made before it */
	#[ApiRoute(verb: 'GET', url: '/api/v1/violations')]
	public function listViolations(int $limit = 50, int $offset = 0, ?int $ruleId = null, ?string $userId = null, ?int $before = null): DataResponse {
		$limit = max(1, min(200, $limit));
		$rows = [];
		foreach ($this->violations->findPage($limit, max(0, $offset), $ruleId, $userId === '' ? null : $userId, $this->keptSince(), $before) as $v) {
			$data = $v->jsonSerialize();
			$data['nameKindLabel'] = $v->getNameKind() !== null ? KindLabels::label($this->l, $v->getNameKind()) : '';
			$data['detectedLabel'] = KindLabels::detection($this->l, $v->getDetected());
			$rows[] = $data;
		}
		return new DataResponse(['violations' => $rows]);
	}

	/**
	 * How many of the kept reports match, and the highest id among them (0 when none): what a deletion by criteria
	 * asks about first, and gives back as "count" and "maxId".
	 *
	 * @param int|null $before Unix seconds: only reports made before it
	 * Also "olderThanDays", a whole number from 1 to AppSettings::REPORT_DAYS_MAX: only reports made more than that many
	 * days ago by the server's clock, which the page counts before it changes the age limit (with $before too: the
	 * earlier time). Read as it came: a typed parameter would be cast (NC:lib/private/AppFramework/Http/Dispatcher.php:
	 * 166-168), "abc" to 0, which would count every kept report.
	 */
	#[ApiRoute(verb: 'GET', url: '/api/v1/violations/summary')]
	public function violationSummary(?int $ruleId = null, ?int $before = null): DataResponse {
		// a criterion it does not know (an account, as the list takes) would leave the count wider than asked
		$this->refuseOtherFields(['ruleId', 'before', 'olderThanDays']);
		$olderThanDays = $this->request->getParams()['olderThanDays'] ?? null;
		if ($olderThanDays !== null) {
			$given = is_string($olderThanDays) && preg_match('/^[1-9]\d{0,4}$/', $olderThanDays) === 1 ? (int)$olderThanDays : $olderThanDays;
			if (!is_int($given) || $given < 1 || $given > AppSettings::REPORT_DAYS_MAX) {
				// TRANSLATORS: an error of the settings API; "olderThanDays" is a name in the request, not translated; %s is a number
				throw new OCSBadRequestException($this->l->t('"olderThanDays" must be a whole number from 1 to %s.', [(string)AppSettings::REPORT_DAYS_MAX]));
			}
			$olderThanDays = $given;
			$cut = AppSettings::daysBefore($this->time->getTime(), $olderThanDays);
			$before = $before === null ? $cut : min($before, $cut);
		}
		return new DataResponse($this->violations->summary($this->keptSince(), $ruleId, $before));
	}

	/**
	 * Refuses a request that names a field other than these: a criterion this version does not know must not be
	 * dropped, which would widen what is counted or deleted. Nextcloud adds "_route" itself, and "format" is its own
	 * choice of the answer's form.
	 *
	 * @param list<string> $fields
	 */
	private function refuseOtherFields(array $fields): void {
		foreach (array_keys($this->request->getParams()) as $key) {
			if (!in_array($key, $fields, true) && !in_array($key, ['_route', 'format'], true)) {
				// TRANSLATORS: an error of the settings API; %s is the name of a field in the request, not translated
				throw new OCSBadRequestException($this->l->t('The request has a field it does not take: %s', [(string)$key]));
			}
		}
	}

	/**
	 * Deletes reports. The JSON body takes one of two forms:
	 * - {"ids": [...]}: these reports, 1 to 200 ids; ids that are gone already are skipped;
	 * - {"maxId": .., "count": .., "ruleId": .., "before": ..}: the kept reports of the rule (null: every rule) made
	 *   before the time (null: any time), with an id up to maxId, as the summary gave them; when more than "count"
	 *   match by now, nothing is deleted (409).
	 * The values are read here with their JSON types, not through the method's parameters: Nextcloud reads a JSON null
	 * or a missing key as "not given" (NC:lib/private/AppFramework/Http/Request.php:306-310), and a misspelled key, a
	 * null, a string from the address or a decimal must never come to mean "every rule". Every key of the chosen form
	 * is required. Each statement deletes at most IQueryBuilder::MAX_IN_PARAMETERS reports on its own, without one
	 * transaction that would hold the reports table, on SQLite the whole database, while uploads write reports; the
	 * warning in the log gives the number actually deleted, also when a statement fails.
	 */
	#[ApiRoute(verb: 'POST', url: '/api/v1/violations/delete')]
	public function deleteViolations(): DataResponse {
		$params = $this->request->getParams();
		$criteriaKeys = ['maxId', 'count', 'ruleId', 'before'];
		$byIds = array_key_exists('ids', $params);
		$givenCriteria = array_values(array_filter($criteriaKeys, static fn (string $key): bool => array_key_exists($key, $params)));
		if ($byIds === ($givenCriteria !== [])) {
			// TRANSLATORS: an error of the settings API; "ids", "maxId", "count", "ruleId" and "before" are names in the request, not translated
			throw new OCSBadRequestException($this->l->t('Give either "ids" or all of "maxId", "count", "ruleId" and "before".'));
		}
		$this->refuseOtherFields($byIds ? ['ids'] : $criteriaKeys);
		if ($byIds) {
			$ids = $params['ids'];
			if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > self::MAX_DELETE_IDS
				|| array_filter($ids, static fn ($id): bool => !is_int($id) || $id < 1) !== []) {
				// TRANSLATORS: an error of the settings API; "ids" is a name in the request, not translated; %s is a number
				throw new OCSBadRequestException($this->l->t('"ids" must be a list of 1 to %s report ids.', [(string)self::MAX_DELETE_IDS]));
			}
			$found = $this->violations->findIds(array_values(array_unique($ids)), $this->keptSince());
			$what = 'given by their ids';
		} else {
			$maxId = $params['maxId'] ?? null;
			$count = $params['count'] ?? null;
			$ruleId = $params['ruleId'] ?? null;
			$before = $params['before'] ?? null;
			if (count($givenCriteria) !== count($criteriaKeys) || !is_int($maxId) || $maxId < 1 || !is_int($count) || $count < 1 || $count === PHP_INT_MAX
				|| ($ruleId !== null && (!is_int($ruleId) || $ruleId < 1)) || ($before !== null && (!is_int($before) || $before < 0))) {
				// TRANSLATORS: an error of the settings API; "maxId", "count", "ruleId", "before" and null are names in the request, not translated
				throw new OCSBadRequestException($this->l->t('"maxId" and "count" must be whole numbers from 1; "ruleId" and "before" whole numbers or null.'));
			}
			// read before the deletion: a deleted rule's name is kept only by its reports
			$ruleWords = 'all rules';
			if ($ruleId !== null) {
				try {
					$ruleWords = 'rule "' . $this->rules->findById($ruleId)->getName() . '" (id ' . $ruleId . ')';
				} catch (DoesNotExistException) {
					$ruleWords = 'deleted rule "' . ($this->violations->newestRuleName($ruleId) ?? '') . '" (id ' . $ruleId . ')';
				}
			}
			$found = $this->violations->findMatching($this->keptSince(), $ruleId, $before, $maxId, $count + 1);
			if (count($found['ids']) > $count) {
				// TRANSLATORS: an error after the question before reports are deleted: more reports matched by then than the question counted
				throw new OCSException($this->l->t('More reports match now than when you were asked. Nothing was deleted; please try again.'), Http::STATUS_CONFLICT);
			}
			$what = $ruleWords . ($before !== null ? ', made before ' . gmdate('Y-m-d\TH:i:s\Z', $before) : '');
		}
		$deleted = 0;
		try {
			foreach (array_chunk($found['ids'], IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
				$deleted += $this->violations->deleteIds($chunk);
			}
		} finally {
			if ($deleted > 0) {
				$this->logger->warning('{by} deleted reports of folder rules: {count}, {what}; the reports chosen were made from {from} to {to}; of them not yet taken up by the hourly notification job: {unnotified}', [
					'app' => Application::APP_ID,
					'count' => $deleted,
					'by' => $this->userSession->getUser()?->getUID() ?? '',
					'what' => $what,
					'from' => gmdate('Y-m-d\TH:i:s\Z', $found['from']),
					'to' => gmdate('Y-m-d\TH:i:s\Z', $found['to']),
					'unnotified' => $found['unnotified'],
				]);
			}
		}
		return new DataResponse(['deleted' => $deleted]);
	}

	#[ApiRoute(verb: 'GET', url: '/api/v1/settings')]
	public function getSettings(): DataResponse {
		return new DataResponse($this->settingsAnswer());
	}

	/**
	 * The settings, with the allowed groups' names for the page: "deleteWithVersionsGroupDetails" as [{id, name,
	 * exists}]. A group that does not exist (any more) keeps its place, named by its id; "exists" is null when the
	 * group's backend does not answer.
	 *
	 * @return array<string, mixed>
	 */
	private function settingsAnswer(): array {
		$settings = $this->settings->toArray();
		$settings['deleteWithVersionsGroupDetails'] = array_map(function (string $id): array {
			try {
				$group = $this->groupManager->get($id);
				return ['id' => $id, 'name' => $group?->getDisplayName() ?? $id, 'exists' => $group !== null];
			} catch (\Throwable $e) {
				$this->logger->warning('Cannot look up the group {group}', ['app' => Application::APP_ID, 'group' => $id, 'exception' => $e]);
				return ['id' => $id, 'name' => $id, 'exists' => null];
			}
		}, $settings['deleteWithVersionsGroups']);
		return $settings;
	}

	/**
	 * Changes the settings given; all of them are checked before any is changed. Left out or null, a setting stays. They
	 * are read from the request as they came, not through typed parameters, which Nextcloud would cast ("abc" would
	 * become 0 days: no limit, and "no" would become true):
	 * - "features": true or false for each feature named; a name that is no feature is skipped
	 * - "notifyAdmins", "composeStoresVersion": true or false
	 * - "reportRetentionDays": a whole number of days
	 * - "deleteWithVersionsGroups": a list of group ids
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/v1/settings')]
	public function setSettings(): DataResponse {
		$params = $this->request->getParams();
		$days = $params['reportRetentionDays'] ?? null;
		if ($days !== null && (!is_int($days) || $days < 0 || $days > AppSettings::REPORT_DAYS_MAX)) {
			// TRANSLATORS: an error of the settings API; "reportRetentionDays" is a name in the request, not translated; %s is a number
			throw new OCSBadRequestException($this->l->t('"reportRetentionDays" must be a whole number from 0 to %s.', [(string)AppSettings::REPORT_DAYS_MAX]));
		}
		$features = $params['features'] ?? [];
		if (!is_array($features)) {
			// TRANSLATORS: an error of the settings API; "features", "true" and "false" are words of the request, not translated
			throw new OCSBadRequestException($this->l->t('"features" must give true or false for each feature.'));
		}
		$features = array_intersect_key($features, array_flip(AppSettings::FEATURES));
		$notifyAdmins = $params['notifyAdmins'] ?? null;
		$composeStoresVersion = $params['composeStoresVersion'] ?? null;
		foreach ($features + ['notifyAdmins' => $notifyAdmins ?? true, 'composeStoresVersion' => $composeStoresVersion ?? true] as $name => $on) {
			if (!is_bool($on)) {
				// TRANSLATORS: an error of the settings API; %s is a name in the request, "true" and "false" are its values: none is translated
				throw new OCSBadRequestException($this->l->t('Give "%s" as true or false.', [$name]));
			}
		}
		$groups = $params['deleteWithVersionsGroups'] ?? null;
		if ($groups !== null) {
			$groups = $this->allowedGroups($groups);
		}
		foreach ($features as $feature => $on) {
			$this->settings->setEnabled($feature, $on);
		}
		if ($groups !== null) {
			$this->changeDeleteGroups($groups);
		}
		if ($notifyAdmins !== null) {
			$this->settings->setNotifyAdmins($notifyAdmins);
		}
		if ($composeStoresVersion !== null) {
			$this->settings->setComposeStoresVersion($composeStoresVersion);
		}
		if ($days !== null) {
			$old = $this->settings->reportDays();
			$invalid = $this->settings->reportDaysInvalid();
			$this->settings->setReportDays($days);
			if ($old !== $days || $invalid !== null) {
				// the cause of what the daily job deletes from then on, which it logs too; a stored limit that was not
				// valid (no limit in effect) is named as it was stored
				$this->logger->warning('{by} changed the age limit of the reports of folder rules from {old} to {new} days (0: no limit)', [
					'app' => Application::APP_ID,
					'by' => $this->userSession->getUser()?->getUID() ?? '',
					'old' => $invalid !== null ? '"' . $invalid . '" (not a whole number of days from 0 to ' . AppSettings::REPORT_DAYS_MAX . ': no limit)' : $old,
					'new' => $days,
				]);
			}
		}
		return new DataResponse($this->settingsAnswer());
	}

	/**
	 * The groups of a request that may delete with versions, checked as the stored ones. A group that is not among the
	 * stored ones yet must exist, and is stored by its own id.
	 *
	 * @return list<string>
	 */
	private function allowedGroups(mixed $given): array {
		$ids = AppSettings::groupIds($given);
		if ($ids === null) {
			// TRANSLATORS: an error of the settings API; "deleteWithVersionsGroups" is a name in the request, not translated
			throw new OCSBadRequestException($this->l->t('"deleteWithVersionsGroups" must be a list of distinct group ids.'));
		}
		$stored = $this->settings->deleteGroups();
		$out = [];
		foreach ($ids as $id) {
			if (!in_array($id, $stored, true)) {
				$group = $this->groupManager->get($id);
				if ($group === null) {
					throw new OCSBadRequestException($this->l->t('There is no group %s.', [$id]));
				}
				$id = $group->getGID();
			}
			if (!in_array($id, $out, true)) {
				$out[] = $id;
			}
		}
		sort($out, SORT_STRING);
		return $out;
	}

	/** @param list<string> $groups */
	private function changeDeleteGroups(array $groups): void {
		$old = $this->settings->deleteGroups();
		$invalid = $this->settings->deleteGroupsInvalid();
		$this->settings->setDeleteGroups($groups);
		if ($old !== $groups || $invalid !== null) {
			$this->logger->warning('{by} changed the groups whose members may delete files with their versions and previews from {old} to {new}', [
				'app' => Application::APP_ID,
				'by' => $this->userSession->getUser()?->getUID() ?? '',
				'old' => $invalid !== null ? '"' . $invalid . '" (not a list of distinct group ids: nobody)' : json_encode($old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
				'new' => json_encode($groups, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			]);
		}
	}

	/**
	 * @param list<string> $kinds
	 * @param list<string> $extensions
	 * @param list<string>|null $alwaysAllowed
	 */
	private function fill(Rule $rule, string $name, string $list, array $kinds, array $extensions, bool $contentCheck,
		bool $refuseCannotTell, ?array $alwaysAllowed, string $mode): void {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 200) {
			throw new OCSBadRequestException($this->l->t('A rule needs a name of at most 200 characters.'));
		}
		if ($list !== TypeList::ALLOW && $list !== TypeList::DENY) {
			throw new OCSBadRequestException($this->l->t('A rule either allows or bans the types it lists.'));
		}
		if ($mode !== Rule::MODE_ENFORCE && $mode !== Rule::MODE_REPORT) {
			throw new OCSBadRequestException($this->l->t('A rule either refuses and reports, or only reports.'));
		}
		$kinds = array_values(array_unique(array_map('strval', $kinds)));
		foreach ($kinds as $kind) {
			if (!FileKinds::exists($kind)) {
				throw new OCSBadRequestException($this->l->t('Unknown file type: %s', [$kind]));
			}
		}
		$clean = [];
		foreach ($extensions as $ext) {
			$ext = strtolower(trim(ltrim((string)$ext, '.')));
			if ($ext === '') {
				continue;
			}
			if (preg_match('/^[a-z0-9_\-]{1,32}$/', $ext) !== 1) {
				throw new OCSBadRequestException($this->l->t('Not a file extension: %s', [$ext]));
			}
			$clean[] = $ext;
		}
		if ($kinds === [] && $clean === []) {
			throw new OCSBadRequestException($this->l->t('A rule needs at least one file type or extension.'));
		}
		$rule->setName($name);
		$rule->setListType($list);
		$rule->setKinds(json_encode($kinds));
		$rule->setExtensions(json_encode(array_values(array_unique($clean))));
		$rule->setAlwaysAllowed($alwaysAllowed === null ? null : json_encode(array_values(array_filter(array_map('trim', array_map('strval', $alwaysAllowed))))));
		$rule->setContentCheck($contentCheck ? 1 : 0);
		$rule->setRefuseCannotTell($refuseCannotTell ? 1 : 0);
		$rule->setMode($mode);
	}

	/** An existing restricted tag, or a new one; never a tag users may assign themselves. */
	private function ruleTag(?int $tagId, string $name): ISystemTag {
		if ($tagId !== null) {
			try {
				$tag = $this->tags->getTagsByIds([(string)$tagId])[(string)$tagId] ?? null;
			} catch (TagNotFoundException) {
				$tag = null;
			}
			if ($tag === null) {
				throw new OCSNotFoundException($this->l->t('No such tag.'));
			}
			if ($tag->isUserAssignable() || !$tag->isUserVisible()) {
				throw new OCSBadRequestException($this->l->t('A rule needs a restricted tag: visible to users, assignable by administrators only.'));
			}
			return $tag;
		}
		try {
			return $this->tags->getTag($name, true, false);
		} catch (TagNotFoundException) {
		}
		try {
			return $this->tags->createTag($name, true, false);
		} catch (TagAlreadyExistsException) {
			// the name differs from another tag's only in capitals, or names a tag users may assign: Nextcloud compares
			// names without regard to case over all tags (NC:lib/private/SystemTag/SystemTagManager.php:179-185)
			// TRANSLATORS: an error when a folder rule is created; its tag in Files is named after the rule
			throw new OCSBadRequestException($this->l->t('Another tag already has this name: choose another name for the rule.'));
		}
	}

	/** The answer to a change that would put Kraken's Sandbox tag on a folder or take it off. */
	private function sandboxRefusal(string $message): DataResponse {
		return new DataResponse(['reason' => 'sandbox_tag', 'message' => $message], Http::STATUS_CONFLICT);
	}

	private function sandboxRuleMessage(): string {
		// TRANSLATORS: an error on a folder rule's folders; Kraken is an administration tool; a Sandbox is a Team folder for training whose contents get deleted
		return $this->l->t('This rule uses the Sandbox tag: its folders can no longer be added or removed.');
	}

	private function findRule(int $id): Rule {
		try {
			return $this->rules->findById($id);
		} catch (DoesNotExistException) {
			throw new OCSNotFoundException($this->l->t('No such rule.'));
		}
	}

	private function tagName(int $tagId): string {
		try {
			$tag = $this->tags->getTagsByIds([(string)$tagId])[(string)$tagId] ?? null;
			return $tag?->getName() ?? '';
		} catch (TagNotFoundException) {
			return '';
		}
	}

	/**
	 * The node with this file id inside the administrator's Files, or null. Root::getFirstNodeByIdInPath accepts a
	 * cached path that only starts with "/<uid>/files", which "files_trashbin" and "files_versions" do as well
	 * (NC:lib/private/Files/Node/Root.php:372-373), so the relative path decides.
	 */
	private function nodeInFiles(Folder $files, int $fileId): ?Node {
		$node = $files->getFirstNodeById($fileId);
		return $node !== null && $files->getRelativePath($node->getPath()) !== null ? $node : null;
	}

	/**
	 * The exempt accounts as given, checked. An id not on the rule yet must name an administrator and is stored as
	 * that account's own id ("Admin" becomes "admin"). An id already on the rule stays even when its account has
	 * lost its rights (it is inactive then), so that a client that writes back what it read is not refused.
	 *
	 * @param mixed $given
	 * @param list<string> $stored
	 * @return list<string> sorted, each once
	 */
	private function exemptAccounts(mixed $given, array $stored): array {
		if (!is_array($given)) {
			throw new OCSBadRequestException($this->l->t('Exempt accounts are given as a list of user ids.'));
		}
		$ids = [];
		foreach ($given as $id) {
			if (!is_string($id) || trim($id) === '') {
				throw new OCSBadRequestException($this->l->t('Exempt accounts are given as a list of user ids.'));
			}
			$ids[trim($id)] = true;
		}
		// before any account is looked up
		if (count($ids) > self::MAX_EXEMPT) {
			throw new OCSBadRequestException($this->l->t('A rule can exempt at most %s accounts.', [(string)self::MAX_EXEMPT]));
		}
		$out = [];
		foreach (array_keys($ids) as $id) {
			$id = (string)$id; // array keys turn numeric ids into integers
			if (!in_array($id, $stored, true)) {
				$user = $this->userManager->get($id);
				if ($user === null || !$this->groupManager->isAdmin($user->getUID())) {
					throw new OCSBadRequestException($this->l->t('Only an administrator can be exempt from a rule: %s', [$id]));
				}
				$id = $user->getUID();
			}
			if (!in_array($id, $out, true)) {
				$out[] = $id;
			}
		}
		sort($out, SORT_STRING);
		return $out;
	}

	/**
	 * The exempt accounts for the page: "name" is the display name, empty when the account no longer exists;
	 * "administrator" is false when the exemption no longer applies (the account lost its rights or is gone).
	 *
	 * @param list<string> $ids
	 * @return list<array{id: string, name: string, administrator: bool}>
	 */
	private function exemptDetails(array $ids): array {
		return array_map(function (string $id): array {
			$user = $this->userManager->get($id);
			return ['id' => $id, 'name' => $user?->getDisplayName() ?? '', 'administrator' => $user !== null && $this->groupManager->isAdmin($id)];
		}, $ids);
	}

	/**
	 * One line in the Nextcloud log for each change of a rule's exempt accounts: their writes leave no other trace.
	 *
	 * @param list<string> $before
	 * @param list<string> $after
	 */
	private function logExemptChange(Rule $rule, array $before, array $after, string $by): void {
		if ($before === $after) {
			return;
		}
		$this->logger->warning('The accounts exempt from the folder rule "{rule}" (id {id}) were changed by {by}: [{before}] -> [{after}]', [
			'app' => Application::APP_ID,
			'rule' => $rule->getName(),
			'id' => $rule->getId(),
			'by' => $by,
			'before' => implode(', ', $before),
			'after' => implode(', ', $after),
		]);
	}

	/** "enabled" as given: true, false, or null when left out; anything else is refused. */
	private function enabledParam(mixed $enabled): ?bool {
		if ($enabled !== null && !is_bool($enabled)) {
			throw new OCSBadRequestException($this->l->t('Give "enabled" as true or false.'));
		}
		return $enabled;
	}

	/** The display name of an account, for the page; "" when there is no id or the account no longer exists. */
	private function displayName(?string $uid): string {
		return $uid === null || $uid === '' ? '' : ($this->userManager->getDisplayName($uid) ?? '');
	}

	/**
	 * A rule as the API answers it: its settings, and the display names of who created it and who changed it last ("" for
	 * an account that was deleted, even when another account took its id since).
	 *
	 * @return array<string, mixed>
	 */
	private function ruleData(Rule $rule): array {
		$data = $rule->jsonSerialize();
		$data['createdByName'] = $rule->isCreatedByGone() ? '' : $this->displayName($rule->getCreatedBy());
		$data['updatedByName'] = $rule->isUpdatedByGone() ? '' : $this->displayName($rule->getUpdatedBy());
		return $data;
	}

	/**
	 * The start of the reports the page shows, counts and deletes: those within the age limit, which the daily job
	 * keeps (0: every report).
	 */
	private function keptSince(): int {
		return $this->settings->reportsKeptSince($this->time->getTime());
	}

	/** A mode in the words of the log, which administrators read. */
	private static function modeWords(?string $mode): string {
		return $mode === Rule::MODE_ENFORCE ? 'refuses and reports' : 'only reports';
	}

	/** One line in the Nextcloud log when a rule is switched on or off: while it is off, its folders take any file. */
	private function logSwitch(Rule $rule, bool $wasOn, string $by): void {
		if ($rule->isEnabled() === $wasOn) {
			return;
		}
		$message = $rule->isEnabled()
			? 'The folder rule "{rule}" (id {id}) was switched on by {by}'
			: 'The folder rule "{rule}" (id {id}) was switched off by {by}; it judges and reports nothing until it is switched on again';
		$this->logger->warning($message, [
			'app' => Application::APP_ID,
			'rule' => $rule->getName(),
			'id' => $rule->getId(),
			'by' => $by,
		]);
	}

	/** The Files of the administrator who uses the page. */
	private function adminFiles(): ?Folder {
		$uid = $this->userSession->getUser()?->getUID();
		if ($uid === null) {
			return null;
		}
		try {
			return $this->rootFolder->getUserFolder($uid);
		} catch (\Exception) {
			return null;
		}
	}

	/**
	 * A file or folder that carries a rule's tag, as the page shows it. "place" says where it is:
	 * - "files": in the administrator's Files, at "path", opened by "link";
	 * - "remote": shared from another server, which stores it: the rule judges only what is written to it through
	 *   this server's WebDAV, uploads by name only; "path" and "link" as for "files" when it is in the
	 *   administrator's Files, empty otherwise;
	 * - "home": in the Files of the user "owner" ("ownerName" is the user's display name), at "path" there;
	 * - "trash": in the trash of the user "owner", "path" is its name there;
	 * - "elsewhere": it exists, but neither in the administrator's Files nor in a user's own files (for example in a
	 *   Team Folder of a group the administrator is not in);
	 * - "gone": it no longer exists.
	 * Another user's folder is found through the file cache alone: nothing of that user is set up for this request.
	 *
	 * @return array{fileId: int, place: string, isFolder: bool, path: string, link: string, owner: string, ownerName: string}
	 */
	private function describeTagged(int $fileId, ?Folder $files): array {
		$out = ['fileId' => $fileId, 'place' => 'gone', 'isFolder' => true, 'path' => '', 'link' => '', 'owner' => '', 'ownerName' => ''];
		$node = $files === null ? null : $this->nodeInFiles($files, $fileId);
		if ($node !== null) {
			// shared from another server: the storage wrapper skips it (FileSystemSetupListener), the WebDAV plugin does not
			$out['place'] = $node->getStorage()->instanceOfStorage(self::FEDERATED_SHARE_STORAGE) ? 'remote' : 'files';
			$out['isFolder'] = $node instanceof Folder;
			$out['path'] = $files->getRelativePath($node->getPath()) ?? $node->getName();
			$out['link'] = $this->urlGenerator->linkToRoute('files.View.showFile', ['fileid' => $fileId]);
			return $out;
		}
		$entry = $this->fileAccess->getByFileId($fileId);
		if ($entry === null) {
			return $out;
		}
		$out['isFolder'] = $entry->getMimeType() === FileInfo::MIMETYPE_FOLDER;
		$storageId = Storage::getStorageId($entry->getStorageId()) ?? '';
		// a share from another server keeps its own file cache, under "shared::<hash>" (files_sharing External\Storage)
		$out['place'] = str_starts_with($storageId, 'shared::') ? 'remote' : 'elsewhere';
		$owner = $out['place'] === 'elsewhere' ? self::homeOwner($storageId) : null;
		$path = $entry->getPath();
		if ($owner === null) {
			return $out;
		}
		if ($path === 'files' || str_starts_with($path, 'files/')) {
			$out['place'] = 'home';
			$out['path'] = substr($path, strlen('files')) ?: '/';
		} elseif (str_starts_with($path, 'files_trashbin/files/')) {
			// the trash keeps "Name.d<deletion time>" for the top item of each deletion
			$out['place'] = 'trash';
			$out['path'] = (string)preg_replace('/^([^\/]*)\.d\d+/', '$1', substr($path, strlen('files_trashbin/files/')));
		} else {
			return $out;
		}
		$out['owner'] = $owner;
		$out['ownerName'] = $this->userManager->getDisplayName($owner) ?? $owner;
		return $out;
	}

	/** The user whose own storage this is ("home::alice", or "object::user:alice" on object storage); null otherwise. */
	private static function homeOwner(string $storageId): ?string {
		foreach (['home::', 'object::user:'] as $prefix) {
			if (str_starts_with($storageId, $prefix)) {
				return substr($storageId, strlen($prefix));
			}
		}
		return null;
	}
}
