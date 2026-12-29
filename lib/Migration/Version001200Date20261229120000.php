<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Stores when a photo was taken */
class Version001200Date20261229120000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('prophoto_state');
		if ($table->hasColumn('taken')) {
			return null;
		}
		$table->addColumn('taken', Types::BIGINT, ['notnull' => false]);
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		// Have the next check for changes read all files again
		$query = $this->db->getQueryBuilder();
		$query->update('prophoto_state')->set('etag', $query->createNamedParameter(''))->executeStatement();
	}
}
