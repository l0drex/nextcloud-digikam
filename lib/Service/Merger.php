<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

/**
 * Three-way merge of tag paths. All arrays are lower case path => path as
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
	 * @param array<string, string> $base state after the last sync
	 * @param array<string, string> $file
	 * @param array<string, string> $cloud
	 * @param bool $twoWay false: the file always wins, tags that only Nextcloud knows stay
	 * @return array<string, string>
	 */
	public static function merge(array $base, array $file, array $cloud, bool $twoWay): array {
		$result = [];
		foreach ($file + $cloud as $key => $path) {
			$key = (string)$key;
			$inFile = isset($file[$key]);
			$inCloud = isset($cloud[$key]);
			if (!$twoWay) {
				$keep = $inFile || !isset($base[$key]);
			} elseif (isset($base[$key])) {
				$keep = $inFile && $inCloud;
			} else {
				$keep = true;
			}
			if ($keep) {
				$result[$key] = $path;
			}
		}
		return $result;
	}
}
