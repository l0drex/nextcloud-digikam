<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Migration;

use Closure;
use OCA\DigikamSync\Service\Store;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Nested tags used to be Nextcloud tags. Syncing their photos again removes those. */
class Version000700Date20261228230000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
		private Store $store,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$query = $this->db->getQueryBuilder();
		$result = $query->select('user_id', 'file_id', 'base')->from('digikamsync_state')->executeQuery();
		$files = [];
		while ($row = $result->fetch()) {
			foreach (json_decode($row['base'], true, 512, JSON_THROW_ON_ERROR) as $path => $tagId) {
				if ($tagId !== 0 && str_contains((string)$path, '/')) {
					$files[(string)$row['user_id']][(int)$row['file_id']] = true;
				}
			}
		}
		$result->closeCursor();
		foreach ($files as $userId => $ids) {
			foreach (array_chunk(array_keys($ids), 500) as $chunk) {
				// Files with an unchanged etag would be skipped
				$query = $this->db->getQueryBuilder();
				$query->update('digikamsync_state')
					->set('etag', $query->createNamedParameter(''))
					->where($query->expr()->in('file_id', $query->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
			}
			$this->store->enqueueAll((string)$userId, array_keys($ids));
		}
	}
}
