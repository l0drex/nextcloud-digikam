<?php

declare(strict_types=1);

namespace OCA\DigikamSync\BackgroundJob;

use OCA\DigikamSync\Service\PhotosBridge;
use OCA\DigikamSync\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class ProcessQueueJob extends TimedJob {
	private const MAX_SECONDS = 240;

	public function __construct(
		ITimeFactory $time,
		private SyncService $sync,
		private PhotosBridge $photos,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		// Edits made in Photos go into the queue first
		$this->photos->run();
		$changed = false;
		$this->sync->processQueue(self::MAX_SECONDS, null, function () use (&$changed): void {
			$changed = true;
		});
		if ($changed) {
			$this->photos->markOutdated();
		}
		$this->photos->run();
	}
}
