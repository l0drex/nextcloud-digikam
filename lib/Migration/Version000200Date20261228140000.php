<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000200Date20261228140000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->createTable('digikamsync_labels');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		foreach (['rating', 'color', 'pick'] as $kind) {
			$table->addColumn($kind, Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			// Changed in Nextcloud, but not in the file yet
			$table->addColumn('new_' . $kind, Types::SMALLINT, ['notnull' => false]);
		}
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['file_id'], 'dks_labels_file');

		$table = $schema->getTable('digikamsync_faces');
		// The digiKam tag of this person. Rows without a size are people who are
		// tagged on the photo, but have no face region.
		$table->addColumn('tag_path', Types::TEXT, ['notnull' => false]);

		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		// Read all photos again, their labels and person tags are not stored yet
		$query = $this->db->getQueryBuilder();
		$query->update('digikamsync_state')->set('etag', $query->createNamedParameter(''))->executeStatement();
	}
}
