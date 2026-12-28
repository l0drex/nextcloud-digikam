<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Metadata;

final class MetadataChange {
	/**
	 * @param list<string> $add tag or label paths to add
	 * @param list<string> $remove tag or label paths to remove
	 * @param list<array{0: Face, 1: string}> $faces region and its new name, '' removes the region
	 */
	public function __construct(
		public readonly array $add = [],
		public readonly array $remove = [],
		public readonly array $faces = [],
	) {
	}

	public function isEmpty(): bool {
		return $this->add === [] && $this->remove === [] && $this->faces === [];
	}
}
