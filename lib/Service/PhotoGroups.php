<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Service;

/** Groups files of the same folder that only differ in their extension, such as a RAW file and its JPEG. */
final class PhotoGroups {
	/**
	 * @param array<int, array{name: string, parent: int, mime: string, date: int}> $files by file id
	 * @return list<array{id: int, count: int, date: int}> the best file of each group, latest first
	 */
	public static function build(array $files): array {
		$groups = [];
		foreach ($files as $id => $file) {
			$groups[$file['parent'] . '/' . self::key($file['name'])][$id] = $file;
		}
		$result = [];
		foreach ($groups as $group) {
			$id = self::sort($group)[0];
			$result[] = ['id' => $id, 'count' => count($group), 'date' => $group[$id]['date']];
		}
		usort($result, static fn (array $a, array $b): int => $b['date'] <=> $a['date']
			// Taken within the same second
			?: strnatcasecmp($files[$b['id']]['name'], $files[$a['id']]['name'])
			?: $b['id'] <=> $a['id']);
		return $result;
	}

	/** The name without its extension. Files with the same key in the same folder belong together. */
	public static function key(string $name): string {
		return mb_strtolower(preg_replace('/(?<=.)\.[^.]*$/u', '', $name) ?? $name);
	}

	/**
	 * @param array<int, array{name: string, mime: string}> $files by file id
	 * @return list<int> file ids, the best to look at first: JPEG, other images, RAW, videos
	 */
	public static function sort(array $files): array {
		uasort($files, static fn (array $a, array $b): int => self::rank($a['mime']) <=> self::rank($b['mime']) ?: strnatcasecmp($a['name'], $b['name']));
		return array_keys($files);
	}

	private static function rank(string $mime): int {
		return match (true) {
			$mime === 'image/jpeg' => 0,
			// RAW is image/x-dcraw in Nextcloud, and browsers cannot show the other image/x- types either
			str_starts_with($mime, 'image/x-') => 2,
			str_starts_with($mime, 'image/') => 1,
			default => 3,
		};
	}
}
