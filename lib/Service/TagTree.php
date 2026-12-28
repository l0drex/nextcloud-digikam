<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

/** Photos by digiKam tag. A tag includes the photos of all tags below it. */
final class TagTree {
	/** @var array<string, array{path: string, files: array<int, true>}> by lower case path */
	private array $tags = [];

	/** @param array<int, list<string>> $tagsOfFiles file id => tag paths */
	public function __construct(array $tagsOfFiles) {
		foreach ($tagsOfFiles as $fileId => $paths) {
			foreach ($paths as $path) {
				$parent = '';
				foreach (explode('/', $path) as $name) {
					$parent .= ($parent === '' ? '' : '/') . $name;
					$key = mb_strtolower($parent);
					$this->tags[$key] ??= ['path' => $parent, 'files' => []];
					$this->tags[$key]['files'][$fileId] = true;
				}
			}
		}
	}

	/** @return list<array{path: string, count: int}> parents come before their children */
	public function counts(): array {
		$result = array_map(static fn (array $tag): array => ['path' => $tag['path'], 'count' => count($tag['files'])], array_values($this->tags));
		usort($result, static fn (array $a, array $b): int => strnatcasecmp($a['path'], $b['path']));
		return $result;
	}

	/** @return list<int> file ids, newest first */
	public function files(string $path): array {
		$ids = array_keys($this->tags[mb_strtolower($path)]['files'] ?? []);
		rsort($ids);
		return $ids;
	}
}
