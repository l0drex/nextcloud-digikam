<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Service;

use OCA\ProPhoto\Metadata\Labels;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\FilesMetadata\Exceptions\FilesMetadataException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * The people, tags and labels a user can see. They are stored once per file, so in a
 * group folder every member sees them. What a user sees depends only on the
 * files they can access.
 */
class LibraryService {
	private const CACHE_SECONDS = 300;
	/** Written by the Photos app, which knows a few more file types */
	private const DATE_TAKEN = 'photos-original_date_time';

	private ICache $cache;

	public function __construct(
		private IRootFolder $root,
		private Store $store,
		private IFileAccess $files,
		private IFilesMetadataManager $metadata,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('prophoto');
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

	/** @return list<array> the face regions of a person, those of the latest photos first */
	public function facesOfPerson(string $userId, string $name): array {
		$faces = array_values(array_filter(
			$this->visibleFaces($userId),
			static fn (array $face): bool => $face['name'] === $name && $face['w'] > 0 && $face['h'] > 0,
		));
		$dates = $this->dates(array_values(array_unique(array_column($faces, 'fileId'))));
		usort($faces, static fn (array $a, array $b): int => [$dates[$b['fileId']] ?? 0, $b['fileId']] <=> [$dates[$a['fileId']] ?? 0, $a['fileId']]);
		return $faces;
	}

	/**
	 * @param list<int> $fileIds
	 * @return array<int, int> file id => when the photo was taken. If that is unknown, when the file was changed.
	 */
	private function dates(array $fileIds): array {
		$dates = [];
		foreach (array_chunk($fileIds, 500) as $chunk) {
			foreach ($this->files->getByFileIds($chunk) as $entry) {
				$dates[$entry->getId()] = $entry->getMTime();
			}
			foreach ($this->metadata->getMetadataForFiles($chunk) as $fileId => $metadata) {
				try {
					$dates[$fileId] = $metadata->getInt(self::DATE_TAKEN);
				} catch (FilesMetadataException) {
					// The Photos app does not know it
				}
			}
		}
		foreach (array_intersect_key($this->store->etags(), $dates) as $fileId => $state) {
			$dates[$fileId] = $state['taken'] ?? $dates[$fileId];
		}
		return $dates;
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

	/** @return list<array{path: string, count: int}> digiKam's tags, parents before their children */
	public function tags(string $userId): array {
		return $this->visibleTags($userId)->counts();
	}

	/** @return list<int> file ids of the tag and all tags below it, newest first */
	public function photosWithTag(string $userId, string $path): array {
		return $this->visibleTags($userId)->files($path);
	}

	/**
	 * All synced images, also those without tags, labels and faces.
	 *
	 * @return list<array{path: string, photos: list<int>}> the folders that directly contain
	 *     images, with file ids. Folders with the latest images come first, images are sorted by name.
	 */
	public function images(string $userId): array {
		$synced = $this->store->etags();
		if ($synced === []) {
			return [];
		}
		$home = $this->root->getUserFolder($userId);
		$folders = $latest = [];
		foreach ($home->searchByMime('image') as $node) {
			$id = $node->getId();
			if (isset($synced[$id])) {
				$date = $synced[$id]['taken'] ?? $node->getMetadata()[self::DATE_TAKEN] ?? $node->getMTime();
				// A file can be in several folders, for example if it is shared
				unset($synced[$id]);
				$path = trim(dirname((string)$home->getRelativePath($node->getPath())), '/');
				$folders[$path][$id] = $node->getName();
				$latest[$path] = max($latest[$path] ?? PHP_INT_MIN, $date);
			}
		}
		uksort($folders, static fn ($a, $b): int => $latest[$b] <=> $latest[$a] ?: strnatcasecmp((string)$a, (string)$b));
		$result = [];
		foreach ($folders as $path => $names) {
			natcasesort($names);
			$result[] = ['path' => (string)$path, 'photos' => array_keys($names)];
		}
		return $result;
	}

	/** @return array{fileId: int, name: string, tags: list<string>, labels: object, faces: list<array>}|null */
	public function photo(string $userId, int $fileId): ?array {
		$file = $this->file($userId, $fileId);
		if ($file === null) {
			return null;
		}
		return [
			'fileId' => $fileId,
			'name' => $file->getName(),
			'tags' => array_map('strval', array_keys($this->store->state($fileId)['base'] ?? [])),
			'labels' => (object)($this->store->labels($fileId)[$fileId] ?? []),
			'faces' => array_map($this->present(...), $this->store->faces($fileId)),
		];
	}

	public function file(string $userId, int $fileId): ?File {
		$node = $this->root->getUserFolder($userId)->getFirstNodeById($fileId);
		return $node instanceof File ? $node : null;
	}

	private function visibleTags(string $userId): TagTree {
		$tags = $this->store->tags();
		return new TagTree($tags === [] ? [] : array_intersect_key($tags, $this->visibleFiles($userId)));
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
			if (isset($visible[$row['fileId']])) {
				$result[] = $this->present($row);
			}
		}
		return $result;
	}

	/**
	 * Searching goes through Nextcloud's own access rules, including the
	 * advanced permissions of group folders.
	 *
	 * @return array<int, true> files with faces, labels or tags that the user can access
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

	private function present(array $row): array {
		return [
			'id' => $row['id'],
			'fileId' => $row['fileId'],
			'name' => $row['face']->name,
		] + $row['face']->toDisplay($row['orientation']);
	}
}
