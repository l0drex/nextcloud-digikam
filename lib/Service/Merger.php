<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

use OCA\DigikamSync\Metadata\Labels;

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
		return self::resolveLabels($base, $file, $result, $twoWay);
	}

	/** A photo has at most one rating, one colour and one pick label. The newest wins. */
	private static function resolveLabels(array $base, array $file, array $result, bool $twoWay): array {
		$byKind = [];
		foreach ($result as $key => $path) {
			$label = Labels::fromPath($path);
			if ($label !== null) {
				$byKind[$label[0]][] = (string)$key;
			}
		}
		foreach ($byKind as $keys) {
			$score = static function (string $key) use ($base, $file, $twoWay): int {
				$new = !isset($base[$key]);
				$inFile = isset($file[$key]);
				if (!$twoWay) {
					return $inFile ? 1 : 0;
				}
				return ($new ? 2 : 0) + ($inFile ? 1 : 0);
			};
			usort($keys, static fn (string $a, string $b): int => $score($b) <=> $score($a));
			foreach (array_slice($keys, 1) as $key) {
				unset($result[$key]);
			}
		}
		return $result;
	}
}
