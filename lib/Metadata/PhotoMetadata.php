<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Metadata;

final class PhotoMetadata {
	/**
	 * @param list<string> $tags full digiKam tag paths, separated by "/"
	 * @param array<string, int> $labels label kind => value, only those that are set
	 * @param list<Face> $faces
	 */
	public function __construct(
		public readonly array $tags = [],
		public readonly array $labels = [],
		public readonly array $faces = [],
		public readonly int $orientation = 1,
	) {
	}

	/** @return list<string> tags, plus the labels written as tag paths */
	public function paths(bool $withLabels): array {
		$paths = $this->tags;
		if ($withLabels) {
			foreach ($this->labels as $kind => $value) {
				$path = Labels::toPath($kind, $value);
				if ($path !== null) {
					$paths[] = $path;
				}
			}
		}
		return $paths;
	}
}
