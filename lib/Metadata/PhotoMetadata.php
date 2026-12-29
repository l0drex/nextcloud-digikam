<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Metadata;

final class PhotoMetadata {
	/**
	 * @param list<string> $tags full digiKam tag paths, separated by "/"
	 * @param array<string, int> $labels label kind => value, only those that are set
	 * @param list<Face> $faces
	 * @param int|null $taken when the photo was taken, see Exif::timestamp()
	 */
	public function __construct(
		public readonly array $tags = [],
		public readonly array $labels = [],
		public readonly array $faces = [],
		public readonly int $orientation = 1,
		public readonly ?int $taken = null,
		public readonly ?string $camera = null,
		public readonly ?string $lens = null,
	) {
	}
}
