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

/** The folder filter's rules and the list of rule violations. */
class Version000100Date20261204120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('cfu_rules')) {
			$t = $schema->createTable('cfu_rules');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 200]);
			$t->addColumn('tag_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('list_type', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('kinds', Types::TEXT, ['notnull' => false]);
			$t->addColumn('extensions', Types::TEXT, ['notnull' => false]);
			$t->addColumn('always_allowed', Types::TEXT, ['notnull' => false]);
			$t->addColumn('content_check', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('refuse_cannot_tell', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('mode', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['tag_id'], 'cfu_rules_tag');
		}

		if (!$schema->hasTable('cfu_violations')) {
			$t = $schema->createTable('cfu_violations');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('rule_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('rule_name', Types::STRING, ['notnull' => true, 'length' => 200]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('path', Types::TEXT, ['notnull' => false]);
			$t->addColumn('file_name', Types::STRING, ['notnull' => true, 'length' => 250]);
			$t->addColumn('name_kind', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('detected', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('refused', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('reason', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('notified', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['created_at'], 'cfu_viol_created');
			$t->addIndex(['notified'], 'cfu_viol_notified');
		}
		return $schema;
	}
}
