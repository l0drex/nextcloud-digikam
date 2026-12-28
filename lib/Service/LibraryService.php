<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

use OC\Files\Search\SearchComparison;
use OC\Files\Search\SearchQuery;
use OCA\FileMetadata\Metadata\Labels;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Search\ISearchComparison;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * The people, tags and labels a user can see. They are stored once per file, so in a
 * group folder every member sees them. What a user sees depends only on the
 * files they can access.
 */
class LibraryService {
	private const CACHE_SECONDS = 300;
	private const SEARCH_SIZE = 500;

	private ICache $cache;

	public function __construct(
		private IRootFolder $root,
		private Store $store,
		private DetailsStore $details,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('filemetadata');
	}

	/** @return list<int> ids of all files with metadata, newest first */
	public function files(string $userId): array {
		$ids = array_keys($this->visibleFiles($userId));
		rsort($ids);
		return $ids;
	}

	/**
	 * @param list<int> $fileIds
	 * @return list<array{fileId: int, name: string, mime: string}>
	 */
	public function describe(string $userId, array $fileIds): array {
		$files = $this->visibleFiles($userId);
		$result = [];
		foreach ($fileIds as $fileId) {
			if (isset($files[$fileId])) {
				$result[] = ['fileId' => $fileId] + $files[$fileId];
			}
		}
		return $result;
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
	public function filesOfPerson(string $userId, string $name): array {
		$ids = [];
		foreach ($this->visibleFaces($userId) as $face) {
			if ($face['name'] === $name) {
				$ids[$face['fileId']] = true;
			}
		}
		krsort($ids);
		return array_keys($ids);
	}

	/** @return array<string, array<int, int>> label kind => value => number of files */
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
	public function filesWithLabel(string $userId, string $kind, int $value): array {
		$ids = array_keys(array_filter($this->visibleLabels($userId), static fn (array $l): bool => ($l[$kind] ?? 0) === $value));
		rsort($ids);
		return $ids;
	}

	/** @return list<array{path: string, count: int}> parents before their children */
	public function tags(string $userId): array {
		return $this->visibleTags($userId)->counts();
	}

	/** @return list<int> file ids of the tag and all tags below it, newest first */
	public function filesWithTag(string $userId, string $path): array {
		return $this->visibleTags($userId)->files($path);
	}

	/** @return array{fileId: int, name: string, mime: string, size: int|float, modified: int, details: object, tags: list<string>, labels: object, faces: list<array>}|null */
	public function details(string $userId, int $fileId): ?array {
		$file = $this->file($userId, $fileId);
		if ($file === null) {
			return null;
		}
		return [
			'fileId' => $fileId,
			'name' => $file->getName(),
			'mime' => $file->getMimeType(),
			'size' => $file->getSize(),
			'modified' => $file->getMTime(),
			'details' => (object)$this->details->get($file),
			'tags' => array_map('strval', array_keys($this->store->state($fileId)['base'] ?? [])),
			'labels' => (object)($this->store->labels($fileId)[$fileId] ?? []),
			'faces' => array_map($this->present(...), $this->store->faces($fileId)),
		];
	}

	private function file(string $userId, int $fileId): ?File {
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
	 * @return array<int, array{name: string, mime: string}> files with metadata that the user can access
	 */
	private function visibleFiles(string $userId): array {
		$fileIds = $this->store->indexedFiles();
		$key = 'files-' . $userId;
		$cached = $this->cache->get($key);
		// Search again if a file was synced since the last search
		if (is_array($cached) && array_diff($fileIds, $cached['checked']) === []) {
			return array_intersect_key($cached['visible'], array_flip($fileIds));
		}
		$folder = $this->root->getUserFolder($userId);
		$visible = [];
		foreach (array_chunk($fileIds, self::SEARCH_SIZE) as $chunk) {
			$query = new SearchQuery(new SearchComparison(ISearchComparison::COMPARE_IN, 'fileid', $chunk), 0, 0, []);
			foreach ($folder->search($query) as $node) {
				$visible[$node->getId()] = ['name' => $node->getName(), 'mime' => $node->getMimeType()];
			}
		}
		$this->cache->set($key, ['checked' => $fileIds, 'visible' => $visible], self::CACHE_SECONDS);
		return $visible;
	}

	private function present(array $row): array {
		return [
			'id' => $row['id'],
			'fileId' => $row['fileId'],
			'name' => $row['face']->name,
		] + $row['face']->toDisplay($row['orientation']);
	}
}
