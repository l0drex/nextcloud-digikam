<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

/**
 * Merges the tags of a file into those in Nextcloud. All arrays are lower case path => path as
 * written, because Nextcloud tags are case-insensitive.
 */
final class Merger {
	/**
	 * @param list<string> $paths
	 * @return array<string, string>
	 */
	public static function key(array $paths): array {
		$result = [];
		foreach ($paths as $path) {
			$result[mb_strtolower($path)] ??= $path;
		}
		return $result;
	}

	/**
	 * The file decides. Tags that were only added in Nextcloud stay.
	 *
	 * @param array<string, string> $base tags that came from the file at the last sync
	 * @param array<string, string> $file
	 * @param array<string, string> $cloud
	 * @return array<string, string>
	 */
	public static function merge(array $base, array $file, array $cloud): array {
		return $file + array_diff_key($cloud, $base);
	}
}
