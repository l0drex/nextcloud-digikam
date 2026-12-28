<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Metadata;

/** What a file says about itself, whatever format it has */
final class Metadata {
	/** General fields in the order they are shown. The value is a list of strings if true. */
	public const DETAILS = ['title' => false, 'description' => false, 'creators' => true, 'copyright' => false, 'created' => false];

	/**
	 * @param list<string> $tags full tag paths, separated by "/"
	 * @param array<string, int> $labels label kind => value, only those that are set
	 * @param list<Face> $faces
	 * @param array<string, string|list<string>> $details keys of DETAILS, only those that are set
	 */
	public function __construct(
		public readonly array $tags = [],
		public readonly array $labels = [],
		public readonly array $faces = [],
		public readonly int $orientation = 1,
		public readonly array $details = [],
	) {
	}

	/**
	 * @param array<string, string|null|list<string>> $details
	 * @return array<string, string|list<string>> without empty ones
	 */
	public static function cleanDetails(array $details): array {
		$result = [];
		foreach ($details as $key => $value) {
			$value = is_array($value) ? array_values(array_filter(array_map(self::cleanText(...), $value), static fn (string $v): bool => $v !== '')) : self::cleanText((string)$value);
			if ($value !== [] && $value !== '') {
				$result[$key] = is_array($value) ? array_slice($value, 0, 50) : $value;
			}
		}
		return $result;
	}

	/** Nextcloud limits the size of all metadata of a file */
	private static function cleanText(string $text): string {
		return mb_substr(trim($text), 0, 1000);
	}

	/**
	 * @param list<string> $tags
	 * @return list<string>
	 */
	public static function cleanTags(array $tags): array {
		$result = [];
		foreach ($tags as $tag) {
			$tag = trim($tag, "/ \t\r\n");
			// digiKam's own bookkeeping, e.g. "scanned for faces"
			if ($tag === '' || preg_match('/^_?_?digikam_(internal|root)/i', $tag)) {
				continue;
			}
			$result[mb_strtolower($tag)] ??= $tag;
		}
		return array_values($result);
	}

	/** @return list<string> keywords that a program stored in a single text */
	public static function splitKeywords(string $keywords): array {
		return preg_split('/[;,]/', $keywords) ?: [];
	}
}
