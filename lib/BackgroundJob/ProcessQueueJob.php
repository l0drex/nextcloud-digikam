<?php

declare(strict_types=1);

namespace OCA\DigikamSync\BackgroundJob;

use OCA\DigikamSync\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class ProcessQueueJob extends TimedJob {
	private const MAX_SECONDS = 240;

	public function __construct(
		ITimeFactory $time,
		private SyncService $sync,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		$this->sync->processQueue(self::MAX_SECONDS);
	}
}
