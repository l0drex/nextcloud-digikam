<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000800Date20261229000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// What file and Nextcloud agreed on after the last sync. One row per file, whoever
		// can access it; user_id is the user whose settings the file is synced with.
		$table = $schema->createTable('prophoto_state');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('etag', Types::STRING, ['notnull' => false, 'length' => 40]);
		$table->addColumn('base', Types::TEXT, ['notnull' => true]);
		$table->addColumn('error', Types::TEXT, ['notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['file_id'], 'pph_state_file');
		$table->addIndex(['user_id'], 'pph_state_user');

		$table = $schema->createTable('prophoto_queue');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('forced', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('attempts', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['user_id', 'file_id'], 'pph_queue_user_file');

		// Rows without a size are people who are tagged on the photo, but have no face region
		$table = $schema->createTable('prophoto_faces');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('name', Types::STRING, ['notnull' => false, 'length' => 255]);
		foreach (['x', 'y', 'w', 'h'] as $column) {
			$table->addColumn($column, Types::FLOAT, ['notnull' => true]);
		}
		$table->addColumn('orientation', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
		$table->addColumn('tag_path', Types::TEXT, ['notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['file_id'], 'pph_faces_file');

		$table = $schema->createTable('prophoto_labels');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		foreach (['rating', 'color', 'pick'] as $kind) {
			$table->addColumn($kind, Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		}
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['file_id'], 'pph_labels_file');

		// Tag paths that Nextcloud cannot store as a tag name unchanged
		$table = $schema->createTable('prophoto_alias');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('tag_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('tag_name', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('path', Types::TEXT, ['notnull' => true]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['tag_id'], 'pph_alias_tag');

		// Faces that this app added to Recognize, one row per face and user
		$table = $schema->createTable('prophoto_photos');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('face_key', Types::STRING, ['notnull' => true, 'length' => 32]);
		$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('detection_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('cluster_id', Types::BIGINT, ['notnull' => true]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['user_id'], 'pph_photos_user');
		$table->addIndex(['detection_id'], 'pph_photos_detection');

		// Files with five stars that were already considered for a user's favorites
		$table = $schema->createTable('prophoto_favorites');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('added', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['user_id', 'file_id'], 'pph_favorites_file');

		return $schema;
	}
}
