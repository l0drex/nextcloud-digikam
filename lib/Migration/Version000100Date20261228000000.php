<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000100Date20261228000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// What file and Nextcloud agreed on after the last sync. One row per file, whoever
		// can access it; user_id is the user whose settings the file is synced with.
		$table = $schema->createTable('digikamsync_state');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('etag', Types::STRING, ['notnull' => false, 'length' => 40]);
		$table->addColumn('base', Types::TEXT, ['notnull' => true]);
		$table->addColumn('error', Types::TEXT, ['notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['file_id'], 'dks_state_file');
		$table->addIndex(['user_id'], 'dks_state_user');

		$table = $schema->createTable('digikamsync_queue');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('forced', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('attempts', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['user_id', 'file_id'], 'dks_queue_user_file');

		$table = $schema->createTable('digikamsync_faces');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('name', Types::STRING, ['notnull' => false, 'length' => 255]);
		// Change made in Nextcloud that is not in the file yet: 0 none, 1 rename, 2 remove
		$table->addColumn('pending', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('new_name', Types::STRING, ['notnull' => false, 'length' => 255]);
		foreach (['x', 'y', 'w', 'h'] as $column) {
			$table->addColumn($column, Types::FLOAT, ['notnull' => true]);
		}
		$table->addColumn('orientation', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['file_id'], 'dks_faces_file');

		// Tag paths that Nextcloud cannot store as a tag name unchanged
		$table = $schema->createTable('digikamsync_alias');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('tag_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('tag_name', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('path', Types::TEXT, ['notnull' => true]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['tag_id'], 'dks_alias_tag');

		return $schema;
	}
}
