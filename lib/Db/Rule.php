<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Db;

use OCA\CircleTechFileUtils\Check\TypeList;
use OCP\AppFramework\Db\Entity;

/**
 * A folder rule: a file-type list, the restricted system tag that attaches it to folders, and its mode.
 *
 * @method string getName()
 * @method void setName(string $name)
 * @method int getTagId()
 * @method void setTagId(int $tagId)
 * @method string getListType()
 * @method void setListType(string $listType)
 * @method string|null getKinds()
 * @method void setKinds(string $kinds)
 * @method string|null getExtensions()
 * @method void setExtensions(string $extensions)
 * @method string|null getAlwaysAllowed()
 * @method void setAlwaysAllowed(string $alwaysAllowed)
 * @method int getContentCheck()
 * @method void setContentCheck(int $contentCheck)
 * @method int getRefuseCannotTell()
 * @method void setRefuseCannotTell(int $refuseCannotTell)
 * @method string getMode()
 * @method void setMode(string $mode)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method string|null getExemptAccounts()
 * @method void setExemptAccounts(?string $exemptAccounts)
 * @method int getEnabled()
 * @method void setEnabled(int $enabled)
 * @method string|null getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method string|null getUpdatedBy()
 * @method void setUpdatedBy(?string $updatedBy)
 * @method int getCreatedByGone()
 * @method void setCreatedByGone(int $createdByGone)
 * @method int getUpdatedByGone()
 * @method void setUpdatedByGone(int $updatedByGone)
 */
class Rule extends Entity implements \JsonSerializable {
	public const MODE_ENFORCE = 'enforce';
	public const MODE_REPORT = 'report';

	protected $name = null;
	protected $tagId = null;
	protected $listType = null;
	protected $kinds = null;
	protected $extensions = null;
	protected $alwaysAllowed = null;
	protected $contentCheck = null;
	protected $refuseCannotTell = null;
	protected $mode = null;
	protected $createdAt = null;
	protected $updatedAt = null;
	/** a JSON list of the user ids whose writes the rule does not judge; null: none */
	protected $exemptAccounts = null;
	/** 1: the rule judges; 0: switched off, it judges and reports nothing */
	protected $enabled = null;
	/** the user id of the administrator who created the rule; null: not recorded (a rule made before 0.5.0) */
	protected $createdBy = null;
	/** the user id of the administrator who changed the rule last; null: not recorded, or not changed by an administrator */
	protected $updatedBy = null;
	/**
	 * 1: the account "createdBy" names was deleted. Its id stays, but an account that later takes the same id is not
	 * the author, so the page shows the id, not that account's name.
	 */
	protected $createdByGone = null;
	/** 1: the account "updatedBy" names was deleted (as createdByGone) */
	protected $updatedByGone = null;

	public function __construct() {
		$this->addType('name', 'string');
		$this->addType('tagId', 'integer');
		$this->addType('listType', 'string');
		$this->addType('kinds', 'string');
		$this->addType('extensions', 'string');
		$this->addType('alwaysAllowed', 'string');
		$this->addType('contentCheck', 'integer');
		$this->addType('refuseCannotTell', 'integer');
		$this->addType('mode', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('exemptAccounts', 'string');
		$this->addType('enabled', 'integer');
		$this->addType('createdBy', 'string');
		$this->addType('updatedBy', 'string');
		$this->addType('createdByGone', 'integer');
		$this->addType('updatedByGone', 'integer');
	}

	/** A rule read from a database without the column (never after the migration) counts as on, as the column's default. */
	public function isEnabled(): bool {
		return $this->enabled === null || (int)$this->enabled === 1;
	}

	public function isCreatedByGone(): bool {
		return (int)$this->createdByGone === 1;
	}

	public function isUpdatedByGone(): bool {
		return (int)$this->updatedByGone === 1;
	}

	/** The administrator who changed the rule now, or null for a change no administrator made. */
	public function changedBy(?string $uid): void {
		$this->setUpdatedBy($uid);
		$this->setUpdatedByGone(0);
	}

	public function isEnforced(): bool {
		return $this->mode === self::MODE_ENFORCE;
	}

	/** @return list<string> */
	public function kindList(): array {
		return self::decodeList($this->kinds);
	}

	/** @return list<string> */
	public function extensionList(): array {
		return self::decodeList($this->extensions);
	}

	/** @return list<string> */
	public function alwaysAllowedList(): array {
		return $this->alwaysAllowed === null ? TypeList::DEFAULT_ALWAYS_ALLOWED : self::decodeList($this->alwaysAllowed);
	}

	/** @return list<string> sorted */
	public function exemptAccountList(): array {
		$ids = self::decodeList($this->exemptAccounts);
		sort($ids, SORT_STRING);
		return $ids;
	}

	public function typeList(): TypeList {
		$kinds = array_values(array_filter($this->kindList(), [\OCA\CircleTechFileUtils\Check\FileKinds::class, 'exists']));
		return new TypeList($this->listType, $kinds, $this->extensionList(), (int)$this->contentCheck === 1, (int)$this->refuseCannotTell === 1, $this->alwaysAllowedList());
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'name' => $this->name,
			'tagId' => $this->tagId,
			'list' => $this->listType,
			'kinds' => $this->kindList(),
			'extensions' => $this->extensionList(),
			'alwaysAllowed' => $this->alwaysAllowedList(),
			'contentCheck' => (int)$this->contentCheck === 1,
			'refuseCannotTell' => (int)$this->refuseCannotTell === 1,
			'mode' => $this->mode,
			'createdAt' => $this->createdAt,
			'updatedAt' => $this->updatedAt,
			'exemptAccounts' => $this->exemptAccountList(),
			'enabled' => $this->isEnabled(),
			'createdBy' => $this->createdBy,
			'updatedBy' => $this->updatedBy,
		];
	}

	/** @return list<string> */
	private static function decodeList(?string $json): array {
		if ($json === null || $json === '') {
			return [];
		}
		$value = json_decode($json, true);
		return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
	}
}
