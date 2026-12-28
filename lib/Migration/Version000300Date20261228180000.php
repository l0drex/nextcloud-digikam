<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000300Date20261228180000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// Faces that this app added to Recognize, one row per face and user
		$table = $schema->createTable('digikamsync_photos');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('face_key', Types::STRING, ['notnull' => true, 'length' => 32]);
		$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('detection_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('cluster_id', Types::BIGINT, ['notnull' => true]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['user_id'], 'dks_photos_user');
		$table->addIndex(['detection_id'], 'dks_photos_detection');

		return $schema;
	}
}
