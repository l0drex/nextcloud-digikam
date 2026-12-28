<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

use OCA\FileMetadata\AppInfo\Application;
use OCA\FileMetadata\Metadata\Labels;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\ITagManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Makes photos with five stars favorites, for the users who want that.
 *
 * Every photo is handled once: a favorite that the user removes stays removed,
 * and favorites that the user added are never taken away.
 */
class Favorites {
	private const OUTDATED = 'favorites_outdated';
	private const TABLE = 'filemetadata_favorites';

	public function __construct(
		private ITagManager $tags,
		private IUserManager $users,
		private LibraryService $library,
		private Store $store,
		private Settings $settings,
		private IDBConnection $db,
		private IAppConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/** Have the next run() compare all photos */
	public function markOutdated(): void {
		$this->config->setValueBool(Application::APP_ID, self::OUTDATED, true);
	}

	public function run(): void {
		$this->config->clearCache();
		if (!$this->config->getValueBool(Application::APP_ID, self::OUTDATED)) {
			return;
		}
		$this->config->setValueBool(Application::APP_ID, self::OUTDATED, false);
		$enabled = $this->settings->usersWithFavorites();
		$handled = $this->handled();
		$best = array_filter($this->store->labels(), static fn (array $labels): bool => ($labels[Labels::RATING] ?? 0) === Labels::MAX[Labels::RATING]);
		foreach (array_unique([...$enabled, ...array_map('strval', array_keys($handled))]) as $userId) {
			try {
				$this->update($userId, in_array($userId, $enabled, true), $handled[$userId] ?? [], $best);
			} catch (\Throwable $e) {
				$this->logger->warning('Could not update the favorites of {user}', ['user' => $userId, 'exception' => $e, 'app' => Application::APP_ID]);
			}
		}
	}

	/** Remove all favorites that this app added */
	public function clear(): void {
		foreach ($this->handled() as $userId => $photos) {
			$this->update((string)$userId, false, $photos, []);
		}
	}

	public function forgetUser(string $userId): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->executeStatement();
	}

	/**
	 * @param array<int, bool> $handled file id => whether this app made it a favorite
	 * @param array<int, mixed> $best file ids of all photos with five stars
	 */
	private function update(string $userId, bool $enabled, array $handled, array $best): void {
		$tags = $this->users->userExists($userId) ? $this->tags->load('files', [], false, $userId) : null;
		if ($tags === null) {
			$this->forgetUser($userId);
			return;
		}
		// Photos that only are out of reach right now, such as on a disk that is not mounted, stay
		foreach ($enabled ? array_diff_key($handled, $best) : $handled as $fileId => $added) {
			if ($added) {
				try {
					$tags->removeFromFavorites($fileId);
				} catch (\Throwable $e) {
					// The photo is gone, and its favorite with it
					$this->logger->debug('Could not remove a favorite', ['exception' => $e, 'app' => Application::APP_ID]);
				}
			}
			$query = $this->db->getQueryBuilder();
			$query->delete(self::TABLE)
				->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
				->andWhere($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
		if (!$enabled) {
			return;
		}
		$favorites = array_fill_keys($tags->getFavorites() ?: [], true);
		foreach ($this->library->photosWithLabel($userId, Labels::RATING, Labels::MAX[Labels::RATING]) as $fileId) {
			if (isset($handled[$fileId])) {
				continue;
			}
			$added = !isset($favorites[$fileId]) && $tags->addToFavorites($fileId);
			$this->db->insertIgnoreConflict(self::TABLE, ['user_id' => $userId, 'file_id' => $fileId, 'added' => $added ? 1 : 0]);
		}
	}

	/** @return array<array<int, bool>> user id => file id => whether this app made it a favorite */
	private function handled(): array {
		$query = $this->db->getQueryBuilder();
		$result = $query->select('user_id', 'file_id', 'added')->from(self::TABLE)->executeQuery();
		$handled = [];
		while ($row = $result->fetch()) {
			$handled[(string)$row['user_id']][(int)$row['file_id']] = (int)$row['added'] === 1;
		}
		$result->closeCursor();
		return $handled;
	}
}
