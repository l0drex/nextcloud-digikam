<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Service;

use OCA\ProPhoto\Metadata\Face;
use OCA\ProPhoto\Metadata\Labels;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Sync state, queue and face index. */
class Store {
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
			$query->update('prophoto_queue')
				->set('forced', $query->createNamedParameter(1, IQueryBuilder::PARAM_INT))
				->set('attempts', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT));
			$this->whereFile($query, $userId, $fileId)->executeStatement();
		}
		// Not a failed insert: PostgreSQL would abort a transaction this runs in
		$this->db->insertIgnoreConflict('prophoto_queue', [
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
		$query->select($query->func()->max('id'))->from('prophoto_queue');
		return (int)$query->executeQuery()->fetchOne();
	}

	/**
	 * Takes files out of the queue. Forced ones come one at a time,
	 * so that none is lost if the process dies. The others come in batches, the
	 * hourly check would find them again.
	 *
	 * @param int $maxId ignore files queued later, among them those that just failed
	 * @return list<array{userId: string, fileId: int, forced: bool, attempts: int}>
	 */
	public function claim(int $maxId, ?string $userId = null): array {
		$query = $this->db->getQueryBuilder();
		$query->select('id', 'user_id', 'file_id', 'forced', 'attempts')->from('prophoto_queue')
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
				$query->delete('prophoto_queue')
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
		$query->update('prophoto_queue')->set('attempts', $query->createNamedParameter($attempts, IQueryBuilder::PARAM_INT));
		$this->whereFile($query, $userId, $fileId)->executeStatement();
	}

	// ---- state

	/** @return array{user: string, etag: string, taken: int|null, base: array<string, int>}|null base: path => tag id, 0 without a Nextcloud tag */
	public function state(int $fileId): ?array {
		$query = $this->db->getQueryBuilder();
		$query->select('user_id', 'etag', 'taken', 'base')->from('prophoto_state')
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$row = $this->rows($query)[0] ?? null;
		return $row === null ? null : [
			'user' => (string)$row['user_id'],
			'etag' => (string)$row['etag'],
			'taken' => $row['taken'] === null ? null : (int)$row['taken'],
			'base' => json_decode($row['base'], true, 512, JSON_THROW_ON_ERROR),
		];
	}

	/** @return array<int, list<string>> file id => paths of its digiKam tags, without people */
	public function tags(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('file_id', 'base')->from('prophoto_state');
		$result = [];
		foreach ($this->rows($query) as $row) {
			$tags = array_keys(json_decode($row['base'], true, 512, JSON_THROW_ON_ERROR));
			if ($tags !== []) {
				$result[(int)$row['file_id']] = array_map('strval', $tags);
			}
		}
		return $result;
	}

	/** @return list<int> synced files that have exactly this digiKam tag */
	public function filesWithTag(string $path): array {
		$key = mb_strtolower($path);
		return array_keys(array_filter($this->tags(), static fn (array $tags): bool => in_array($key, array_map('mb_strtolower', $tags), true)));
	}

	/** @param array<string, int> $base */
	public function saveState(string $userId, int $fileId, string $etag, array $base, ?int $taken, ?string $error): void {
		$json = json_encode((object)$base, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		if ($this->state($fileId) === null) {
			$query = $this->db->getQueryBuilder();
			$query->insert('prophoto_state')->values([
				'user_id' => $query->createNamedParameter($userId),
				'file_id' => $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'etag' => $query->createNamedParameter($etag),
				'base' => $query->createNamedParameter($json),
				'taken' => $query->createNamedParameter($taken, $taken === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'error' => $query->createNamedParameter($error),
			])->executeStatement();
			return;
		}
		$query = $this->db->getQueryBuilder();
		$query->update('prophoto_state')
			->set('user_id', $query->createNamedParameter($userId))
			->set('etag', $query->createNamedParameter($etag))
			->set('base', $query->createNamedParameter($json))
			->set('taken', $query->createNamedParameter($taken, $taken === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->set('error', $query->createNamedParameter($error))
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** @return array<int, array{user: string, etag: string, taken: int|null}> by file id */
	public function etags(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('file_id', 'user_id', 'etag', 'taken')->from('prophoto_state');
		$result = [];
		foreach ($this->rows($query) as $row) {
			$result[(int)$row['file_id']] = [
				'user' => (string)$row['user_id'],
				'etag' => (string)$row['etag'],
				'taken' => $row['taken'] === null ? null : (int)$row['taken'],
			];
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
		$query->selectDistinct('s.file_id')->from('prophoto_state', 's')
			->innerJoin('s', 'prophoto_faces', 'f', $query->expr()->eq('s.file_id', 'f.file_id'))
			->where($query->expr()->in('s.user_id', $query->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)));
		return array_fill_keys(array_map('intval', array_column($this->rows($query), 'file_id')), true);
	}

	/** Only if the file is synced with this user's settings, others may still have access */
	public function forgetFile(string $userId, int $fileId): void {
		if (($this->state($fileId)['user'] ?? null) !== $userId) {
			return;
		}
		foreach (['prophoto_state', 'prophoto_faces', 'prophoto_labels'] as $table) {
			$query = $this->db->getQueryBuilder();
			$query->delete($table)
				->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
	}

	public function forgetUser(string $userId): void {
		$query = $this->db->getQueryBuilder();
		$query->select('file_id')->from('prophoto_state')
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		foreach ($this->rows($query) as $row) {
			$this->forgetFile($userId, (int)$row['file_id']);
		}
		$query = $this->db->getQueryBuilder();
		$query->delete('prophoto_queue')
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
		$query->select('file_id', 'error')->from('prophoto_state')
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->isNotNull('error'))
			->orderBy('id', 'DESC')->setMaxResults(20);
		return [
			'synced' => $count('prophoto_state'),
			'queued' => $count('prophoto_queue'),
			'failed' => $count('prophoto_state', true),
			'errors' => array_map(static fn (array $row): array => [
				'fileId' => (int)$row['file_id'], 'message' => (string)$row['error'],
			], $this->rows($query)),
		];
	}

	/** @return list<int> files with at least one face, label or tag */
	public function indexedFiles(): array {
		$ids = array_fill_keys(array_keys($this->tags()), true);
		foreach (['prophoto_faces', 'prophoto_labels'] as $table) {
			$query = $this->db->getQueryBuilder();
			$query->selectDistinct('file_id')->from($table);
			foreach ($this->rows($query) as $row) {
				$ids[(int)$row['file_id']] = true;
			}
		}
		return array_keys($ids);
	}

	// ---- faces

	/** @return list<array{id: int, fileId: int, face: Face, orientation: int}> */
	public function faces(?int $fileId = null): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from('prophoto_faces')->orderBy('id');
		if ($fileId !== null) {
			$query->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		}
		return array_map(static fn (array $row): array => [
			'id' => (int)$row['id'],
			'fileId' => (int)$row['file_id'],
			'face' => new Face((string)$row['name'], (float)$row['x'], (float)$row['y'], (float)$row['w'], (float)$row['h']),
			'orientation' => (int)$row['orientation'],
		], $this->rows($query));
	}

	/** @param list<array{0: Face, 1: string|null}> $faces with the tag path of the person */
	public function replaceFaces(int $fileId, array $faces, int $orientation): void {
		$this->transaction(function () use ($fileId, $faces, $orientation): void {
			$query = $this->db->getQueryBuilder();
			$query->delete('prophoto_faces')
				->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			foreach ($faces as [$face, $tagPath]) {
				$query = $this->db->getQueryBuilder();
				$query->insert('prophoto_faces')->values([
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
		$query->select('tag_path')->from('prophoto_faces')
			->where($query->expr()->isNotNull('tag_path'))
			->andWhere($query->expr()->gt('w', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		return Merger::key(array_column($this->rows($query), 'tag_path'));
	}

	// ---- labels

	/** @return array<int, array<string, int>> file id => label kind => value */
	public function labels(?int $fileId = null): array {
		$result = [];
		foreach ($this->labelRows($fileId) as $row) {
			foreach (array_keys(Labels::MAX) as $kind) {
				$value = (int)$row[$kind];
				if ($value > 0) {
					$result[(int)$row['file_id']][$kind] = $value;
				}
			}
		}
		return $result;
	}

	/** @param array<string, int> $labels */
	public function replaceLabels(int $fileId, array $labels): void {
		$query = $this->db->getQueryBuilder();
		$query->delete('prophoto_labels')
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
		$query->insert('prophoto_labels')->values($values)->executeStatement();
	}

	private function labelRows(?int $fileId): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from('prophoto_labels');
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
