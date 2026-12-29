<?php

declare(strict_types=1);

namespace OCA\ProPhoto\BackgroundJob;

use OCA\ProPhoto\Service\ContactLinks;
use OCA\ProPhoto\Service\Favorites;
use OCA\ProPhoto\Service\PhotosBridge;
use OCA\ProPhoto\Service\Settings;
use OCA\ProPhoto\Service\SyncService;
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
		private ContactLinks $contacts,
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
		$this->contacts->markOutdated();
	}
}
