<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Listener;

use OCA\FileMetadata\Service\Favorites;
use OCA\FileMetadata\Service\SyncService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** @template-implements IEventListener<UserDeletedEvent> */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private SyncService $sync,
		private Favorites $favorites,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->sync->forgetUser($event->getUser()->getUID());
			$this->favorites->forgetUser($event->getUser()->getUID());
		}
	}
}
