<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Migration;

use OCA\FileMetadata\Service\Favorites;
use OCA\FileMetadata\Service\PhotosBridge;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

class RemoveFromPhotos implements IRepairStep {
	public function __construct(
		private PhotosBridge $photos,
		private Favorites $favorites,
	) {
	}

	public function getName(): string {
		return 'Remove digiKam faces and favorites from the Photos app';
	}

	public function run(IOutput $output): void {
		$this->photos->clear();
		$this->favorites->clear();
	}
}
