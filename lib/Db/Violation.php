<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One file that broke a rule: refused, or let through and reported.
 *
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getRuleId()
 * @method void setRuleId(int $ruleId)
 * @method string getRuleName()
 * @method void setRuleName(string $ruleName)
 * @method string|null getUserId()
 * @method void setUserId(?string $userId)
 * @method string|null getPath()
 * @method void setPath(?string $path)
 * @method string getFileName()
 * @method void setFileName(string $fileName)
 * @method string|null getNameKind()
 * @method void setNameKind(?string $nameKind)
 * @method string|null getDetected()
 * @method void setDetected(?string $detected)
 * @method string getCode()
 * @method void setCode(string $code)
 * @method int getRefused()
 * @method void setRefused(int $refused)
 * @method string|null getReason()
 * @method void setReason(?string $reason)
 * @method int getNotified()
 * @method void setNotified(int $notified)
 */
class Violation extends Entity implements \JsonSerializable {
	/** why a breaking file was let through */
	public const REASON_REPORT_MODE = 'report-mode';
	public const REASON_CANNOT_TELL = 'cannot-tell';
	public const REASON_OVERWRITE = 'direct-overwrite';
	public const REASON_NO_PART_FILES = 'no-part-files';
	public const REASON_FOLDER_CAP = 'folder-cap';

	protected $createdAt = null;
	protected $ruleId = null;
	protected $ruleName = null;
	protected $userId = null;
	protected $path = null;
	protected $fileName = null;
	protected $nameKind = null;
	protected $detected = null;
	protected $code = null;
	protected $refused = null;
	protected $reason = null;
	protected $notified = null;

	public function __construct() {
		$this->addType('createdAt', 'integer');
		$this->addType('ruleId', 'integer');
		$this->addType('ruleName', 'string');
		$this->addType('userId', 'string');
		$this->addType('path', 'string');
		$this->addType('fileName', 'string');
		$this->addType('nameKind', 'string');
		$this->addType('detected', 'string');
		$this->addType('code', 'string');
		$this->addType('refused', 'integer');
		$this->addType('reason', 'string');
		$this->addType('notified', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'createdAt' => $this->createdAt,
			'ruleId' => $this->ruleId,
			'ruleName' => $this->ruleName,
			'userId' => $this->userId,
			'path' => $this->path,
			'fileName' => $this->fileName,
			'nameKind' => $this->nameKind,
			'detected' => $this->detected,
			'code' => $this->code,
			'refused' => (int)$this->refused === 1,
			'reason' => $this->reason,
		];
	}
}
