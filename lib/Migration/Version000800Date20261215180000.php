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
 * The hidden links of "Delete with versions and previews" (lib/Delete/PendingCopies.php): one row for each copy of a
 * deleted file that waits to be overwritten.
 */
class Version000800Date20261215180000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('cfu_delete_pending')) {
			return null;
		}
		$table = $schema->createTable('cfu_delete_pending');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('run_id', Types::STRING, ['notnull' => true, 'length' => 32]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
		$table->addColumn('ref', Types::TEXT, ['notnull' => true]);
		// where the file was (lib/Delete/FilePlace.php)
		$table->addColumn('place', Types::TEXT, ['notnull' => true]);
		$table->addColumn('link', Types::TEXT, ['notnull' => true]);
		$table->addColumn('inode', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('deleted', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('written', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$table->addColumn('error', Types::STRING, ['notnull' => false, 'length' => 255]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
		// when the hourly job or the request last worked on it; 0: not yet
		$table->addColumn('tried_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['run_id'], 'cfu_delpend_run');
		$table->addIndex(['file_id'], 'cfu_delpend_file');
		$table->addIndex(['user_id'], 'cfu_delpend_user');
		return $schema;
	}
}
