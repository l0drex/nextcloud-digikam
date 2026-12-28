<?php

declare(strict_types=1);

namespace OCA\DigikamSync\BackgroundJob;

use OCA\DigikamSync\Service\Favorites;
use OCA\DigikamSync\Service\PhotosBridge;
use OCA\DigikamSync\Service\Settings;
use OCA\DigikamSync\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Finds changes that no event announced, such as files changed directly on a disk */
class CrawlJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private Settings $settings,
		private SyncService $sync,
		private PhotosBridge $photos,
		private Favorites $favorites,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		foreach ($this->settings->users() as $userId) {
			$this->sync->crawl($userId);
		}
		// Members of a group may have come or gone
		$this->photos->markOutdated();
		$this->favorites->markOutdated();
	}
}
