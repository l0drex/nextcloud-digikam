<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

use OCA\DigikamSync\AppInfo\Application;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Config\IUserMountCache;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Shows digiKam's people in the Photos app, for everyone who can access the
 * photos. Names changed there are treated like names changed in this app.
 */
class PhotosBridge {
	private const OUTDATED = 'photos_outdated';

	public function __construct(
		private RecognizeStore $recognize,
		private LibraryService $library,
		private Store $store,
		private Settings $settings,
		private IUserMountCache $mounts,
		private IDBConnection $db,
		private IAppConfig $config,
	) {
	}

	/** @return string '' if people can be shown in Photos, otherwise what is missing */
	public function problem(): string {
		return match (true) {
			!$this->recognize->isInstalled() => 'not-installed',
			$this->recognize->recognizesFaces() => 'recognition-on',
			default => '',
		};
	}

	/** Have the next run() compare all faces. Without it, only edits in Photos are looked for. */
	public function markOutdated(): void {
		$this->config->setValueBool(Application::APP_ID, self::OUTDATED, true);
	}

	public function run(): void {
		if (!$this->recognize->isInstalled()) {
			return;
		}
		$rows = $this->rows();
		if ($this->recognize->recognizesFaces()) {
			$this->remove($rows);
			return;
		}
		$this->config->clearCache();
		$outdated = $this->config->getValueBool(Application::APP_ID, self::OUTDATED);
		if ($this->takeEdits($rows) || $outdated) {
			$this->config->setValueBool(Application::APP_ID, self::OUTDATED, false);
			$this->publish();
		}
	}

	/** Remove everything this app added to Recognize */
	public function clear(): void {
		if ($this->recognize->isInstalled()) {
			$this->remove($this->rows());
			$this->recognize->removeFaces(array_keys($this->recognize->faces()));
		}
	}

	/**
	 * Names that differ from what was published were changed in Photos. Those
	 * faces are removed here and published again under the name that then counts.
	 *
	 * @param list<array> $rows
	 * @return bool whether there was anything to do
	 */
	private function takeEdits(array $rows): bool {
		$faces = $this->recognize->faces();
		$edited = [];
		foreach ($rows as $row) {
			$now = $faces[$row['detection']] ?? null;
			unset($faces[$row['detection']]);
			if ($now !== null && $now['title'] === $row['name']) {
				continue;
			}
			$edited[] = $row;
			// Faces that were only taken off a person come back. Otherwise one click on
			// "delete person" would remove the faces from all photos.
			if ($now !== null && $now['title'] !== null && LibraryService::isValidName($now['title'])) {
				$this->rename($row, $now['title']);
				$edited[array_key_last($edited)]['newCluster'] = $now['cluster'];
			}
		}
		$this->remove($edited);
		// Copies that Recognize made for users who got access
		$this->recognize->removeFaces(array_keys($faces));
		return $edited !== [] || $faces !== [];
	}

	private function rename(array $row, string $name): void {
		foreach ($this->library->photo($row['user'], $row['file'])['faces'] ?? [] as $face) {
			if (self::key($face) === $row['key']) {
				$this->library->changeFace($row['user'], $row['file'], $face['id'], $name);
				return;
			}
		}
	}

	private function publish(): void {
		$files = $this->store->filesOf($this->settings->usersWithPhotosApp());
		$users = [];
		foreach (array_keys($files) as $fileId) {
			foreach ($this->mounts->getMountsForFileId($fileId) as $mount) {
				$users[$mount->getUser()->getUID()] = true;
			}
		}

		$wanted = [];
		foreach (array_keys($users) as $userId) {
			foreach ($this->library->visibleFaces((string)$userId) as $face) {
				// Recognize does not allow numbers as names
				if ($face['name'] !== '' && !ctype_digit($face['name']) && isset($files[$face['fileId']])) {
					$wanted[$userId . '/' . $face['fileId'] . '/' . self::key($face)] = [(string)$userId, $face];
				}
			}
		}

		$obsolete = [];
		foreach ($this->rows() as $row) {
			$id = $row['user'] . '/' . $row['file'] . '/' . $row['key'];
			if (isset($wanted[$id])) {
				unset($wanted[$id]);
			} else {
				$obsolete[] = $row;
			}
		}
		$persons = [];
		foreach (array_chunk($wanted, 200) as $chunk) {
			$this->store->transaction(function () use ($chunk, &$persons): void {
				foreach ($chunk as [$userId, $face]) {
					$cluster = $persons[$userId][$face['name']] ??= $this->recognize->person($userId, $face['name']);
					$detection = $this->recognize->addFace($userId, $face['fileId'], $cluster, self::region($face));
					$this->insertRow($userId, $face, $detection, $cluster);
				}
			});
		}
		// Last, so that a person does not disappear in between
		$this->remove($obsolete);
	}

	/** People without a face region are shown with the whole photo */
	private static function region(array $face): array {
		if ($face['w'] <= 0) {
			return ['x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0];
		}
		$x = max(0.0, $face['x']);
		$y = max(0.0, $face['y']);
		return ['x' => $x, 'y' => $y, 'w' => min($face['w'], 1 - $x), 'h' => min($face['h'], 1 - $y)];
	}

	private static function key(array $face): string {
		$region = array_map(static fn (string $f): string => number_format($face[$f], 4, '.', ''), ['x', 'y', 'w', 'h']);
		return md5($face['name'] . "\n" . implode(' ', $region));
	}

	/** @param list<array> $rows */
	private function remove(array $rows): void {
		if ($rows === []) {
			return;
		}
		$this->store->transaction(function () use ($rows): void {
			$this->recognize->removeFaces(array_column($rows, 'detection'));
			foreach (array_chunk(array_column($rows, 'id'), 500) as $chunk) {
				$query = $this->db->getQueryBuilder();
				$query->delete('digikamsync_photos')
					->where($query->expr()->in('id', $query->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
			}
			$this->recognize->removeEmptyPersons(array_values(array_unique(array_filter(
				array_merge(array_column($rows, 'cluster'), array_column($rows, 'newCluster')),
			))));
		});
	}

	private function insertRow(string $userId, array $face, int $detection, int $cluster): void {
		$query = $this->db->getQueryBuilder();
		$query->insert('digikamsync_photos')->values([
			'user_id' => $query->createNamedParameter($userId),
			'file_id' => $query->createNamedParameter($face['fileId'], IQueryBuilder::PARAM_INT),
			'face_key' => $query->createNamedParameter(self::key($face)),
			'name' => $query->createNamedParameter($face['name']),
			'detection_id' => $query->createNamedParameter($detection, IQueryBuilder::PARAM_INT),
			'cluster_id' => $query->createNamedParameter($cluster, IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	/** @return list<array{id: int, user: string, file: int, key: string, name: string, detection: int, cluster: int}> */
	private function rows(): array {
		$query = $this->db->getQueryBuilder();
		$result = $query->select('*')->from('digikamsync_photos')->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'id' => (int)$row['id'],
				'user' => (string)$row['user_id'],
				'file' => (int)$row['file_id'],
				'key' => (string)$row['face_key'],
				'name' => (string)$row['name'],
				'detection' => (int)$row['detection_id'],
				'cluster' => (int)$row['cluster_id'],
			];
		}
		$result->closeCursor();
		return $rows;
	}
}
