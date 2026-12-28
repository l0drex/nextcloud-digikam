<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Metadata;

final class MetadataChange {
	/**
	 * @param list<string> $add tag paths to add
	 * @param list<string> $remove tag paths to remove
	 * @param list<array{0: Face, 1: string}> $faces region and its new name, '' removes the region
	 * @param array<string, int> $labels label kind => new value, 0 removes the label
	 */
	public function __construct(
		public readonly array $add = [],
		public readonly array $remove = [],
		public readonly array $faces = [],
		public readonly array $labels = [],
	) {
	}

	public function isEmpty(): bool {
		return $this->add === [] && $this->remove === [] && $this->faces === [] && $this->labels === [];
	}
}
