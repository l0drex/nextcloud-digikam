<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Migration;

use OCA\DigikamSync\Service\PhotosBridge;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

class RemoveFromPhotos implements IRepairStep {
	public function __construct(
		private PhotosBridge $photos,
	) {
	}

	public function getName(): string {
		return 'Remove digiKam faces from the Photos app';
	}

	public function run(IOutput $output): void {
		$this->photos->clear();
	}
}
