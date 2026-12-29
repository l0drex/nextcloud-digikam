<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Service;

use OCA\ProPhoto\Metadata\Labels;
use OCA\ProPhoto\Metadata\PhotoMetadata;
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
		private PhotoFile $photos,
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
		$details = $this->details(array_values(array_unique(array_column($faces, 'fileId'))));
		usort($faces, static fn (array $a, array $b): int => [$details[$b['fileId']]['date'] ?? 0, $b['fileId']] <=> [$details[$a['fileId']]['date'] ?? 0, $a['fileId']]);
		return $faces;
	}

	/**
	 * For showing photos: those with the same name in the same folder are one entry.
	 *
	 * @param list<int> $fileIds
	 * @return list<array{id: int, count: int}> latest first, see PhotoGroups
	 */
	public function grouped(array $fileIds): array {
		return array_map(
			static fn (array $group): array => ['id' => $group['id'], 'count' => $group['count']],
			PhotoGroups::build($this->details($fileIds)),
		);
	}

	/**
	 * @param list<int> $fileIds
	 * @return array<int, array{name: string, parent: int, mime: string, date: int}> by file id. The date
	 *     is when the photo was taken. If that is unknown, it is when the file was changed.
	 */
	private function details(array $fileIds): array {
		$details = [];
		if ($fileIds === []) {
			return $details;
		}
		$synced = $this->store->etags();
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$metadata = $this->metadata->getMetadataForFiles($chunk);
			foreach ($this->files->getByFileIds($chunk) as $entry) {
				$id = $entry->getId();
				$date = $synced[$id]['taken'] ?? null;
				if ($date === null && isset($metadata[$id])) {
					try {
						$date = $metadata[$id]->getInt(self::DATE_TAKEN);
					} catch (FilesMetadataException) {
						// The Photos app does not know it
					}
				}
				$details[$id] = [
					'name' => $entry->getName(),
					'parent' => (int)$entry['parent'],
					'mime' => $entry->getMimeType(),
					'date' => $date ?? $entry->getMTime(),
				];
			}
		}
		return $details;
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
	 * @return list<array{path: string, photos: list<array{id: int, count: int}>}> the folders that
	 *     directly contain images, see grouped(). Folders with the latest images come first,
	 *     the images in them start with the earliest one.
	 */
	public function images(string $userId): array {
		$synced = $this->store->etags();
		if ($synced === []) {
			return [];
		}
		$home = $this->root->getUserFolder($userId);
		$paths = [];
		foreach ($home->searchByMime('image') as $node) {
			$id = $node->getId();
			if (isset($synced[$id])) {
				// A file can be in several folders, for example if it is shared
				$paths[$id] ??= trim(dirname((string)$home->getRelativePath($node->getPath())), '/');
			}
		}
		$folders = [];
		// The latest image comes first, so the folders are in the right order already
		foreach ($this->grouped(array_keys($paths)) as $photo) {
			$folders[$paths[$photo['id']]][] = $photo;
		}
		return array_map(
			static fn (int|string $path, array $photos): array => ['path' => (string)$path, 'photos' => array_reverse($photos)],
			array_keys($folders),
			$folders,
		);
	}

	/** @return array{fileId: int, name: string, tags: list<string>, labels: object, faces: list<array>, taken: int|null, changed: int, camera: string|null, lens: string|null, group: list<array{id: int, name: string}>}|null */
	public function photo(string $userId, int $fileId): ?array {
		$file = $this->file($userId, $fileId);
		if ($file === null) {
			return null;
		}
		try {
			$metadata = $this->photos->read($file);
		} catch (\Exception) {
			// The sync reports files that cannot be read
			$metadata = new PhotoMetadata();
		}
		return [
			'fileId' => $fileId,
			'name' => $file->getName(),
			'tags' => array_map('strval', array_keys($this->store->state($fileId)['base'] ?? [])),
			'labels' => (object)($this->store->labels($fileId)[$fileId] ?? []),
			'faces' => array_map($this->present(...), $this->store->faces($fileId)),
			// Without a time zone, see Exif::timestamp()
			'taken' => $metadata->taken,
			'changed' => $file->getMTime(),
			'camera' => $metadata->camera,
			'lens' => $metadata->lens,
			'group' => $this->group($file),
		];
	}

	/** @return list<array{id: int, name: string}> the file and those that belong to it, the best first */
	private function group(File $file): array {
		$key = PhotoGroups::key($file->getName());
		$files = [$file->getId() => ['name' => $file->getName(), 'mime' => $file->getMimeType()]];
		foreach ($file->getParent()->getDirectoryListing() as $node) {
			if ($node instanceof File && PhotoFile::isSupported($node->getMimeType()) && PhotoGroups::key($node->getName()) === $key) {
				$files[$node->getId()] = ['name' => $node->getName(), 'mime' => $node->getMimeType()];
			}
		}
		return array_map(static fn (int $id): array => ['id' => $id, 'name' => $files[$id]['name']], PhotoGroups::sort($files));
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
