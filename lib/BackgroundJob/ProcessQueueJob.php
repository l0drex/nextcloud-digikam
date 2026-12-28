<?php

declare(strict_types=1);

namespace OCA\FileMetadata\BackgroundJob;

use OCA\FileMetadata\Service\Favorites;
use OCA\FileMetadata\Service\PhotosBridge;
use OCA\FileMetadata\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class ProcessQueueJob extends TimedJob {
	private const MAX_SECONDS = 240;

	public function __construct(
		ITimeFactory $time,
		private SyncService $sync,
		private PhotosBridge $photos,
		private Favorites $favorites,
	) {
		parent::__construct($time);
		$this->setInterval(60);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		$changed = false;
		$this->sync->processQueue(self::MAX_SECONDS, null, function () use (&$changed): void {
			$changed = true;
		});
		if ($changed) {
			$this->photos->markOutdated();
			$this->favorites->markOutdated();
		}
		$this->photos->run();
		$this->favorites->run();
	}
}
