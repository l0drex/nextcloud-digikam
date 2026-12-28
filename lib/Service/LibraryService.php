<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

use OCA\DigikamSync\Metadata\Labels;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * The people and labels a user can see. They are stored once per file, so in a
 * group folder every member sees them. What a user sees depends only on the
 * files they can access.
 */
class LibraryService {
	private const CACHE_SECONDS = 300;

	private ICache $cache;

	public function __construct(
		private IRootFolder $root,
		private Store $store,
		private Settings $settings,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('digikamsync');
	}

	/** @return list<array{name: string, count: int, cover: array}> */
	public function people(string $userId): array {
		$people = [];
		foreach ($this->visibleFaces($userId) as $face) {
			$people[$face['name']][] = $face;
		}
		$result = [];
		foreach ($people as $name => $faces) {
			// The largest face makes the best picture
			usort($faces, static fn (array $a, array $b): int => $b['w'] * $b['h'] <=> $a['w'] * $a['h']);
			$result[] = [
				'name' => (string)$name,
				'count' => count(array_unique(array_column($faces, 'fileId'))),
				'cover' => $faces[0],
			];
		}
		usort($result, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strnatcasecmp($a['name'], $b['name']));
		return $result;
	}

	/** @return list<int> file ids, newest first */
	public function photosOfPerson(string $userId, string $name): array {
		$ids = [];
		foreach ($this->visibleFaces($userId) as $face) {
			if ($face['name'] === $name) {
				$ids[$face['fileId']] = true;
			}
		}
		krsort($ids);
		return array_keys($ids);
	}

	/** @return array<string, array<int, int>> label kind => value => number of photos */
	public function labels(string $userId): array {
		$result = array_fill_keys(array_keys(Labels::MAX), []);
		foreach ($this->visibleLabels($userId) as $labels) {
			foreach ($labels as $kind => $value) {
				$result[$kind][$value] = ($result[$kind][$value] ?? 0) + 1;
			}
		}
		return $result;
	}

	/** @return list<int> file ids, newest first */
	public function photosWithLabel(string $userId, string $kind, int $value): array {
		$ids = array_keys(array_filter($this->visibleLabels($userId), static fn (array $l): bool => ($l[$kind] ?? 0) === $value));
		rsort($ids);
		return $ids;
	}

	/** @param int $value 0 removes the label */
	public function changeLabel(string $userId, int $fileId, string $kind, int $value): bool {
		$file = $this->file($userId, $fileId);
		if ($file === null || !$this->editable($file)) {
			return false;
		}
		$this->store->setPendingLabel($fileId, $kind, $value);
		$this->queue($fileId);
		return true;
	}

	/** @return array{fileId: int, name: string, editable: bool, labels: object, faces: list<array>}|null */
	public function photo(string $userId, int $fileId): ?array {
		$file = $this->file($userId, $fileId);
		if ($file === null) {
			return null;
		}
		return [
			'fileId' => $fileId,
			'name' => $file->getName(),
			'editable' => $this->editable($file),
			'labels' => (object)($this->store->labels($fileId)[$fileId] ?? []),
			'faces' => array_values(array_filter(array_map($this->present(...), $this->store->faces($fileId)))),
		];
	}

	/** @return int number of faces that will be renamed */
	public function rename(string $userId, string $oldName, string $newName): int {
		$changed = 0;
		$editable = [];
		foreach ($this->visibleFaces($userId) as $face) {
			if ($face['name'] !== $oldName) {
				continue;
			}
			$id = $face['fileId'];
			if (!isset($editable[$id])) {
				$file = $this->file($userId, $id);
				$editable[$id] = $file !== null && $this->editable($file);
			}
			if ($editable[$id]) {
				$this->store->setPending($face['id'], Store::RENAME, $newName);
				$this->queue($id);
				$changed++;
			}
		}
		return $changed;
	}

	/** @param string $name '' removes the face */
	public function changeFace(string $userId, int $fileId, int $faceId, string $name): bool {
		$file = $this->file($userId, $fileId);
		if ($file === null || !$this->editable($file)) {
			return false;
		}
		foreach ($this->store->faces($fileId) as $row) {
			if ($row['id'] === $faceId) {
				$this->store->setPending($faceId, $name === '' ? Store::REMOVE : Store::RENAME, $name);
				$this->queue($fileId);
				return true;
			}
		}
		return false;
	}

	/** "/" and "|" separate the levels of a tag inside the photo */
	public static function isValidName(string $name): bool {
		return trim($name) !== '' && mb_check_encoding($name, 'UTF-8') && mb_strlen($name) <= 200
			&& !preg_match('#[/|\x00-\x1F]#u', $name);
	}

	private function queue(int $fileId): void {
		$state = $this->store->state($fileId);
		if ($state !== null) {
			$this->store->enqueue($state['user'], $fileId, true);
		}
	}

	private function file(string $userId, int $fileId): ?File {
		$node = $this->root->getUserFolder($userId)->getFirstNodeById($fileId);
		return $node instanceof File ? $node : null;
	}

	/** The person editing needs write access, and whoever set up the sync must allow writing */
	private function editable(File $file): bool {
		$state = $this->store->state($file->getId());
		return $state !== null
			&& $this->settings->writeBack($state['user'])
			&& $file->isUpdateable()
			&& $file->getMimeType() === 'image/jpeg';
	}

	/** @return array<int, array<string, int>> file id => label kind => value */
	private function visibleLabels(string $userId): array {
		$labels = $this->store->labels();
		return $labels === [] ? [] : array_intersect_key($labels, $this->visibleFiles($userId));
	}

	/** @return list<array> */
	public function visibleFaces(string $userId): array {
		$rows = $this->store->faces();
		if ($rows === []) {
			return [];
		}
		$visible = $this->visibleFiles($userId);
		$result = [];
		foreach ($rows as $row) {
			if (isset($visible[$row['fileId']]) && ($face = $this->present($row)) !== null) {
				$result[] = $face;
			}
		}
		return $result;
	}

	/**
	 * Searching goes through Nextcloud's own access rules, including the
	 * advanced permissions of group folders.
	 *
	 * @return array<int, true> files with faces or labels that the user can access
	 */
	private function visibleFiles(string $userId): array {
		$fileIds = $this->store->indexedFiles();
		$key = 'files-' . $userId;
		$cached = $this->cache->get($key);
		// Search again if a file was synced since the last search
		if (is_array($cached) && array_diff($fileIds, $cached['checked']) === []) {
			return array_fill_keys($cached['visible'], true);
		}
		$found = [];
		foreach (['image', 'video'] as $type) {
			foreach ($this->root->getUserFolder($userId)->searchByMime($type) as $node) {
				$found[] = $node->getId();
			}
		}
		$visible = array_values(array_intersect($fileIds, $found));
		$this->cache->set($key, ['checked' => $fileIds, 'visible' => $visible], self::CACHE_SECONDS);
		return array_fill_keys($visible, true);
	}

	private function present(array $row): ?array {
		if ($row['pending'] === Store::REMOVE) {
			return null;
		}
		return [
			'id' => $row['id'],
			'fileId' => $row['fileId'],
			'name' => $row['pending'] === Store::RENAME ? $row['newName'] : $row['face']->name,
		] + $row['face']->toDisplay($row['orientation']);
	}
}
