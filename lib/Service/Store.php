<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

use OCA\DigikamSync\Metadata\Face;
use OCA\DigikamSync\Metadata\Labels;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Sync state, queue and face index. */
class Store {
	public const RENAME = 1;
	public const REMOVE = 2;

	private const MAX_ATTEMPTS = 5;
	private const BATCH = 50;

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/** Many small commits are slow, each one waits for the disk */
	public function transaction(callable $action): void {
		$this->db->beginTransaction();
		try {
			$action();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	// ---- queue

	public function enqueue(string $userId, int $fileId, bool $force = false): void {
		if ($force) {
			$query = $this->db->getQueryBuilder();
			$query->update('digikamsync_queue')
				->set('forced', $query->createNamedParameter(1, IQueryBuilder::PARAM_INT))
				->set('attempts', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT));
			$this->whereFile($query, $userId, $fileId)->executeStatement();
		}
		// Not a failed insert: PostgreSQL would abort a transaction this runs in
		$this->db->insertIgnoreConflict('digikamsync_queue', [
			'user_id' => $userId,
			'file_id' => $fileId,
			'forced' => (int)$force,
		]);
	}

	/** @param list<int> $fileIds */
	public function enqueueAll(string $userId, array $fileIds): void {
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$this->transaction(function () use ($userId, $chunk): void {
				foreach ($chunk as $fileId) {
					$this->enqueue($userId, $fileId);
				}
			});
		}
	}

	public function lastQueueId(): int {
		$query = $this->db->getQueryBuilder();
		$query->select($query->func()->max('id'))->from('digikamsync_queue');
		return (int)$query->executeQuery()->fetchOne();
	}

	/**
	 * Takes files out of the queue. Changes made in Nextcloud come first and one
	 * at a time, so that none is lost if the process dies. The others come in
	 * batches, the hourly check would find them again.
	 *
	 * @param int $maxId ignore files queued later, among them those that just failed
	 * @return list<array{userId: string, fileId: int, forced: bool, attempts: int}>
	 */
	public function claim(int $maxId, ?string $userId = null): array {
		$query = $this->db->getQueryBuilder();
		$query->select('id', 'user_id', 'file_id', 'forced', 'attempts')->from('digikamsync_queue')
			->where($query->expr()->lte('id', $query->createNamedParameter($maxId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->lt('attempts', $query->createNamedParameter(self::MAX_ATTEMPTS, IQueryBuilder::PARAM_INT)))
			->orderBy('forced', 'DESC')->addOrderBy('id')->setMaxResults(self::BATCH);
		if ($userId !== null) {
			$query->andWhere($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		}
		$rows = $this->rows($query);
		if ($rows !== [] && (bool)$rows[0]['forced']) {
			$rows = [$rows[0]];
		}
		$claimed = [];
		$this->transaction(function () use ($rows, &$claimed): void {
			foreach ($rows as $row) {
				$query = $this->db->getQueryBuilder();
				$query->delete('digikamsync_queue')
					->where($query->expr()->eq('id', $query->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
				// Another process may have taken it in the meantime
				if ($query->executeStatement() === 1) {
					$claimed[] = [
						'userId' => (string)$row['user_id'],
						'fileId' => (int)$row['file_id'],
						'forced' => (bool)$row['forced'],
						'attempts' => (int)$row['attempts'],
					];
				}
			}
		});
		return $claimed;
	}

	/** Puts a file back after a failure. It is given up after a few attempts. */
	public function requeue(string $userId, int $fileId, bool $force, int $attempts): void {
		if ($attempts >= self::MAX_ATTEMPTS) {
			return;
		}
		$this->enqueue($userId, $fileId, $force);
		$query = $this->db->getQueryBuilder();
		$query->update('digikamsync_queue')->set('attempts', $query->createNamedParameter($attempts, IQueryBuilder::PARAM_INT));
		$this->whereFile($query, $userId, $fileId)->executeStatement();
	}

	// ---- state

	/** @return array{user: string, etag: string, base: array<string, int>}|null base: path => tag id */
	public function state(int $fileId): ?array {
		$query = $this->db->getQueryBuilder();
		$query->select('user_id', 'etag', 'base')->from('digikamsync_state')
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$row = $this->rows($query)[0] ?? null;
		return $row === null ? null : [
			'user' => (string)$row['user_id'],
			'etag' => (string)$row['etag'],
			'base' => json_decode($row['base'], true, 512, JSON_THROW_ON_ERROR),
		];
	}

	/** @param array<string, int> $base */
	public function saveState(string $userId, int $fileId, string $etag, array $base, ?string $error): void {
		$json = json_encode((object)$base, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		if ($this->state($fileId) === null) {
			$query = $this->db->getQueryBuilder();
			$query->insert('digikamsync_state')->values([
				'user_id' => $query->createNamedParameter($userId),
				'file_id' => $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'etag' => $query->createNamedParameter($etag),
				'base' => $query->createNamedParameter($json),
				'error' => $query->createNamedParameter($error),
			])->executeStatement();
			return;
		}
		$query = $this->db->getQueryBuilder();
		$query->update('digikamsync_state')
			->set('user_id', $query->createNamedParameter($userId))
			->set('etag', $query->createNamedParameter($etag))
			->set('base', $query->createNamedParameter($json))
			->set('error', $query->createNamedParameter($error))
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** @return array<int, array{user: string, etag: string}> by file id */
	public function etags(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('file_id', 'user_id', 'etag')->from('digikamsync_state');
		$result = [];
		foreach ($this->rows($query) as $row) {
			$result[(int)$row['file_id']] = ['user' => (string)$row['user_id'], 'etag' => (string)$row['etag']];
		}
		return $result;
	}

	/**
	 * @param list<string> $userIds
	 * @return array<int, true> file ids with faces that are synced with the settings of these users
	 */
	public function filesOf(array $userIds): array {
		if ($userIds === []) {
			return [];
		}
		$query = $this->db->getQueryBuilder();
		$query->selectDistinct('s.file_id')->from('digikamsync_state', 's')
			->innerJoin('s', 'digikamsync_faces', 'f', $query->expr()->eq('s.file_id', 'f.file_id'))
			->where($query->expr()->in('s.user_id', $query->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)));
		return array_fill_keys(array_map('intval', array_column($this->rows($query), 'file_id')), true);
	}

	/** Forget what was synced. The next sync then only adds and never removes tags. */
	public function resetState(string $userId): void {
		$query = $this->db->getQueryBuilder();
		$query->update('digikamsync_state')
			->set('etag', $query->createNamedParameter(''))
			->set('base', $query->createNamedParameter('{}'))
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->executeStatement();
	}

	/** Only if the file is synced with this user's settings, others may still have access */
	public function forgetFile(string $userId, int $fileId): void {
		if (($this->state($fileId)['user'] ?? null) !== $userId) {
			return;
		}
		foreach (['digikamsync_state', 'digikamsync_faces', 'digikamsync_labels'] as $table) {
			$query = $this->db->getQueryBuilder();
			$query->delete($table)
				->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
	}

	public function forgetUser(string $userId): void {
		$query = $this->db->getQueryBuilder();
		$query->select('file_id')->from('digikamsync_state')
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		foreach ($this->rows($query) as $row) {
			$this->forgetFile($userId, (int)$row['file_id']);
		}
		$query = $this->db->getQueryBuilder();
		$query->delete('digikamsync_queue')
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->executeStatement();
	}

	/** @return array{synced: int, queued: int, failed: int, errors: list<array{fileId: int, message: string}>} */
	public function status(string $userId): array {
		$count = function (string $table, bool $failed = false) use ($userId): int {
			$query = $this->db->getQueryBuilder();
			$query->select($query->func()->count('*', 'count'))->from($table)
				->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
			if ($failed) {
				$query->andWhere($query->expr()->isNotNull('error'));
			}
			return (int)$this->rows($query)[0]['count'];
		};
		$query = $this->db->getQueryBuilder();
		$query->select('file_id', 'error')->from('digikamsync_state')
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->isNotNull('error'))
			->orderBy('id', 'DESC')->setMaxResults(20);
		return [
			'synced' => $count('digikamsync_state'),
			'queued' => $count('digikamsync_queue'),
			'failed' => $count('digikamsync_state', true),
			'errors' => array_map(static fn (array $row): array => [
				'fileId' => (int)$row['file_id'], 'message' => (string)$row['error'],
			], $this->rows($query)),
		];
	}

	/** @return list<int> files with at least one face or label */
	public function indexedFiles(): array {
		$ids = [];
		foreach (['digikamsync_faces', 'digikamsync_labels'] as $table) {
			$query = $this->db->getQueryBuilder();
			$query->selectDistinct('file_id')->from($table);
			foreach ($this->rows($query) as $row) {
				$ids[(int)$row['file_id']] = true;
			}
		}
		return array_keys($ids);
	}

	// ---- faces

	/** @return list<array{id: int, fileId: int, face: Face, orientation: int, pending: int, newName: string}> */
	public function faces(?int $fileId = null): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from('digikamsync_faces')->orderBy('id');
		if ($fileId !== null) {
			$query->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		}
		return array_map(static fn (array $row): array => [
			'id' => (int)$row['id'],
			'fileId' => (int)$row['file_id'],
			'face' => new Face((string)$row['name'], (float)$row['x'], (float)$row['y'], (float)$row['w'], (float)$row['h']),
			'orientation' => (int)$row['orientation'],
			'pending' => (int)$row['pending'],
			'newName' => (string)$row['new_name'],
		], $this->rows($query));
	}

	/** @param list<array{0: Face, 1: string|null}> $faces with the tag path of the person */
	public function replaceFaces(int $fileId, array $faces, int $orientation): void {
		$this->transaction(function () use ($fileId, $faces, $orientation): void {
			$query = $this->db->getQueryBuilder();
			$query->delete('digikamsync_faces')
				->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			foreach ($faces as [$face, $tagPath]) {
				$query = $this->db->getQueryBuilder();
				$query->insert('digikamsync_faces')->values([
					'file_id' => $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
					'name' => $query->createNamedParameter(mb_substr($face->name, 0, 255)),
					'x' => $query->createNamedParameter($face->x),
					'y' => $query->createNamedParameter($face->y),
					'w' => $query->createNamedParameter($face->w),
					'h' => $query->createNamedParameter($face->h),
					'orientation' => $query->createNamedParameter($orientation, IQueryBuilder::PARAM_INT),
					'tag_path' => $query->createNamedParameter($tagPath),
				])->executeStatement();
			}
		});
	}

	/** @return array<string, string> lower case path => path, tags that digiKam gave to a face */
	public function personTags(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('tag_path')->from('digikamsync_faces')
			->where($query->expr()->isNotNull('tag_path'))
			->andWhere($query->expr()->gt('w', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		return Merger::key(array_column($this->rows($query), 'tag_path'));
	}

	public function setPending(int $faceId, int $pending, string $name = ''): void {
		$query = $this->db->getQueryBuilder();
		$query->update('digikamsync_faces')
			->set('pending', $query->createNamedParameter($pending, IQueryBuilder::PARAM_INT))
			->set('new_name', $query->createNamedParameter($name))
			->where($query->expr()->eq('id', $query->createNamedParameter($faceId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	// ---- labels

	/**
	 * What users see: changes made in Nextcloud count before they are in the file.
	 *
	 * @return array<int, array<string, int>> file id => label kind => value
	 */
	public function labels(?int $fileId = null): array {
		$result = [];
		foreach ($this->labelRows($fileId) as $row) {
			foreach (array_keys(Labels::MAX) as $kind) {
				$value = (int)($row['new_' . $kind] ?? $row[$kind]);
				if ($value > 0) {
					$result[(int)$row['file_id']][$kind] = $value;
				}
			}
		}
		return $result;
	}

	/**
	 * @param array<string, int> $inFile
	 * @return array<string, int> labels changed in Nextcloud that differ from the file
	 */
	public function pendingLabels(int $fileId, array $inFile): array {
		$result = [];
		foreach ($this->labelRows($fileId) as $row) {
			foreach (array_keys(Labels::MAX) as $kind) {
				if ($row['new_' . $kind] !== null && (int)$row['new_' . $kind] !== ($inFile[$kind] ?? 0)) {
					$result[$kind] = (int)$row['new_' . $kind];
				}
			}
		}
		return $result;
	}

	public function setPendingLabel(int $fileId, string $kind, int $value): void {
		$this->db->insertIgnoreConflict('digikamsync_labels', ['file_id' => $fileId]);
		$query = $this->db->getQueryBuilder();
		$query->update('digikamsync_labels')
			->set('new_' . $kind, $query->createNamedParameter($value, IQueryBuilder::PARAM_INT))
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** @param array<string, int> $labels */
	public function replaceLabels(int $fileId, array $labels): void {
		$query = $this->db->getQueryBuilder();
		$query->delete('digikamsync_labels')
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		if ($labels === []) {
			return;
		}
		$query = $this->db->getQueryBuilder();
		$values = ['file_id' => $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)];
		foreach ($labels as $kind => $value) {
			$values[$kind] = $query->createNamedParameter($value, IQueryBuilder::PARAM_INT);
		}
		$query->insert('digikamsync_labels')->values($values)->executeStatement();
	}

	private function labelRows(?int $fileId): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from('digikamsync_labels');
		if ($fileId !== null) {
			$query->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		}
		return $this->rows($query);
	}

	private function whereFile(IQueryBuilder $query, string $userId, int $fileId): IQueryBuilder {
		return $query->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
	}

	private function rows(IQueryBuilder $query): array {
		$result = $query->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}
}
