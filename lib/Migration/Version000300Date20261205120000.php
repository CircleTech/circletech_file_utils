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

/** The administrators whose writes a rule does not judge: a JSON list of user ids, null for none. */
class Version000300Date20261205120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('cfu_rules');
		if ($table->hasColumn('exempt_accounts')) {
			return null;
		}
		$table->addColumn('exempt_accounts', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
