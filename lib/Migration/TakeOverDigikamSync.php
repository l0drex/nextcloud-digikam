<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Migration;

use OCP\Config\IUserConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * This app was called digiKam Sync up to version 0.7. Migrations cannot do this,
 * Nextcloud only applies their schema when an app is installed.
 */
class TakeOverDigikamSync implements IRepairStep {
	private const OLD_APP = 'digikamsync';
	private const APP = 'filemetadata';

	/** Tables to take over, with their columns. The queue is filled again by the next check for changes. */
	private const TABLES = [
		'state' => ['user_id', 'file_id', 'base'],
		'faces' => ['file_id', 'name', 'x', 'y', 'w', 'h', 'orientation', 'tag_path'],
		'labels' => ['file_id', 'rating', 'color', 'pick'],
		'alias' => ['tag_id', 'tag_name', 'path'],
		'photos' => ['user_id', 'file_id', 'face_key', 'name', 'detection_id', 'cluster_id'],
		'favorites' => ['user_id', 'file_id', 'added'],
	];

	public function __construct(
		private IDBConnection $db,
		private IUserConfig $config,
	) {
	}

	public function getName(): string {
		return 'Take over the data of digiKam Sync';
	}

	public function run(IOutput $output): void {
		// Installing again keeps the data of this app
		if ($this->hasData()) {
			return;
		}
		foreach (self::TABLES as $name => $columns) {
			if ($this->db->tableExists(self::OLD_APP . '_' . $name)) {
				$this->copy($name, $columns);
			}
		}
		foreach ($this->config->getValuesByUsers(self::OLD_APP, 'folder') as $userId => $folder) {
			$this->config->setValueString((string)$userId, self::APP, 'folder', (string)$folder);
		}
		foreach (['photos_app', 'favorites'] as $key) {
			foreach ($this->config->searchUsersByValueBool(self::OLD_APP, $key, true) as $userId) {
				$this->config->setValueBool((string)$userId, self::APP, $key, true);
			}
		}
	}

	/** @param list<string> $columns */
	private function copy(string $name, array $columns): void {
		$last = 0;
		do {
			$query = $this->db->getQueryBuilder();
			$query->select('*')->from(self::OLD_APP . '_' . $name)
				->where($query->expr()->gt('id', $query->createNamedParameter($last)))
				->orderBy('id')->setMaxResults(500);
			$result = $query->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();
			$this->db->beginTransaction();
			foreach ($rows as $row) {
				$last = (int)$row['id'];
				$insert = $this->db->getQueryBuilder();
				$values = [];
				foreach ($columns as $column) {
					$values[$column] = $insert->createNamedParameter($row[$column] ?? null);
				}
				if ($name === 'state') {
					// Have every file read again, older versions stored less about it
					$values['etag'] = $insert->createNamedParameter('');
				}
				$insert->insert(self::APP . '_' . $name)->values($values)->executeStatement();
			}
			$this->db->commit();
		} while ($rows !== []);
	}

	private function hasData(): bool {
		$query = $this->db->getQueryBuilder();
		$result = $query->select('id')->from(self::APP . '_state')->setMaxResults(1)->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}
}
