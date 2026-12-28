<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Metadata;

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
}
