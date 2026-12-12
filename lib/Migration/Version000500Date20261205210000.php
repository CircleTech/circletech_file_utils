<?php

/**
 * SPDX-FileCopyrightText: 2026 CircleTech, s.r.o.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\CircleTechFileUtils\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * A rule can be switched off ("enabled" 0), and keeps who created it and who changed it last (user ids, null for a
 * rule made before 0.5.0), with a mark for each when that account was deleted. Every existing rule stays on. The
 * violations get an index for the count and the list by rule.
 */
class Version000500Date20261205210000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		$rules = $schema->getTable('cfu_rules');
		if (!$rules->hasColumn('enabled')) {
			// a number, as content_check: Nextcloud wants boolean columns nullable
			$rules->addColumn('enabled', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$changed = true;
		}
		foreach (['created_by', 'updated_by'] as $column) {
			if (!$rules->hasColumn($column)) {
				$rules->addColumn($column, Types::STRING, ['notnull' => false, 'length' => 64]);
				$changed = true;
			}
			if (!$rules->hasColumn($column . '_gone')) {
				$rules->addColumn($column . '_gone', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
				$changed = true;
			}
		}
		$violations = $schema->getTable('cfu_violations');
		if (!$violations->hasIndex('cfu_viol_rule')) {
			$violations->addIndex(['rule_id', 'created_at'], 'cfu_viol_rule');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
