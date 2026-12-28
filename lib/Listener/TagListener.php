<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Listener;

use OCA\DigikamSync\Service\Settings;
use OCA\DigikamSync\Service\Store;
use OCA\DigikamSync\Service\TagStore;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\SystemTag\TagAssignedEvent;
use OCP\SystemTag\TagUnassignedEvent;

/** @template-implements IEventListener<TagAssignedEvent|TagUnassignedEvent> */
class TagListener implements IEventListener {
	public function __construct(
		private Settings $settings,
		private Store $store,
		private TagStore $tags,
	) {
	}

	public function handle(Event $event): void {
		if ((!$event instanceof TagAssignedEvent && !$event instanceof TagUnassignedEvent)
			|| $event->getObjectType() !== 'files' || $this->tags->isBusy()) {
			return;
		}
		foreach ($event->getObjectIds() as $fileId) {
			$state = $this->store->state((int)$fileId);
			if ($state !== null && $this->settings->writeBack($state['user'])) {
				$this->store->enqueue($state['user'], (int)$fileId, true);
			}
		}
	}
}
