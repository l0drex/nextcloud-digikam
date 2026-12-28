<?php

declare(strict_types=1);

namespace OCA\FileMetadata\BackgroundJob;

use OCA\FileMetadata\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** Started by a user who changed the settings or asked for a sync */
class CrawlUserJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private SyncService $sync,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		$this->sync->crawl((string)$argument['user']);
	}
}
