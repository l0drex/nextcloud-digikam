<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * The tables in which Recognize keeps faces. The Photos app shows people from
 * there. Recognize has no API to add faces, so everything that depends on its
 * internals is in this class.
 */
class RecognizeStore {
	/** Stands in for the face vector and marks faces of this app, also if Recognize copies them */
	private const MARKER = '[20261228.5,0.5]';

	public function __construct(
		private IDBConnection $db,
		private IAppManager $apps,
		private IAppConfig $config,
	) {
	}

	public function isInstalled(): bool {
		return $this->apps->isEnabledForAnyone('recognize')
			&& $this->db->tableExists('recognize_face_detections')
			&& $this->db->tableExists('recognize_face_clusters');
	}

	/** With recognition on, Recognize finds the same faces itself and compares all face vectors */
	public function recognizesFaces(): bool {
		return $this->config->getValueString('recognize', 'faces.enabled', 'false') === 'true';
	}

	/**
	 * @return array<int, array{cluster: int|null, title: string|null}> detection id => the person it
	 *     belongs to now, only faces of this app
	 */
	public function faces(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('d.id', 'd.cluster_id', 'c.title')
			->from('recognize_face_detections', 'd')
			->leftJoin('d', 'recognize_face_clusters', 'c', $query->expr()->eq('d.cluster_id', 'c.id'))
			->where($query->expr()->eq('d.face_vector', $query->createNamedParameter(self::MARKER)));
		$result = [];
		$rows = $query->executeQuery();
		while ($row = $rows->fetch()) {
			$result[(int)$row['id']] = [
				'cluster' => $row['cluster_id'] === null ? null : (int)$row['cluster_id'],
				'title' => $row['title'] === null ? null : (string)$row['title'],
			];
		}
		$rows->closeCursor();
		return $result;
	}

	/** @return int id of the user's person with this name */
	public function person(string $userId, string $name): int {
		$query = $this->db->getQueryBuilder();
		$query->select('id')->from('recognize_face_clusters')
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('title', $query->createNamedParameter($name)))
			->orderBy('id')->setMaxResults(1);
		$id = $query->executeQuery()->fetchOne();
		if ($id !== false) {
			return (int)$id;
		}
		$query = $this->db->getQueryBuilder();
		$query->insert('recognize_face_clusters')->values([
			'user_id' => $query->createNamedParameter($userId),
			'title' => $query->createNamedParameter($name),
		])->executeStatement();
		return $query->getLastInsertId();
	}

	/** @param array{x: float, y: float, w: float, h: float} $region */
	public function addFace(string $userId, int $fileId, int $clusterId, array $region): int {
		$query = $this->db->getQueryBuilder();
		$query->insert('recognize_face_detections')->values([
			'user_id' => $query->createNamedParameter($userId),
			'file_id' => $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
			'x' => $query->createNamedParameter($region['x']),
			'y' => $query->createNamedParameter($region['y']),
			'width' => $query->createNamedParameter($region['w']),
			'height' => $query->createNamedParameter($region['h']),
			'face_vector' => $query->createNamedParameter(self::MARKER),
			'cluster_id' => $query->createNamedParameter($clusterId, IQueryBuilder::PARAM_INT),
			'threshold' => $query->createNamedParameter(0, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		return $query->getLastInsertId();
	}

	/** @param list<int> $detectionIds */
	public function removeFaces(array $detectionIds): void {
		foreach (array_chunk($detectionIds, 500) as $chunk) {
			$query = $this->db->getQueryBuilder();
			$query->delete('recognize_face_detections')
				->where($query->expr()->in('id', $query->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				// Never touch a face that Recognize found itself
				->andWhere($query->expr()->eq('face_vector', $query->createNamedParameter(self::MARKER)))
				->executeStatement();
		}
	}

	/** @param list<int> $clusterIds */
	public function removeEmptyPersons(array $clusterIds): void {
		foreach ($clusterIds as $id) {
			$query = $this->db->getQueryBuilder();
			$query->select('id')->from('recognize_face_detections')
				->where($query->expr()->eq('cluster_id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
				->setMaxResults(1);
			if ($query->executeQuery()->fetchOne() !== false) {
				continue;
			}
			$query = $this->db->getQueryBuilder();
			$query->delete('recognize_face_clusters')
				->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
	}
}
