<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Listener;

use OCA\FileMetadata\Service\Favorites;
use OCA\FileMetadata\Service\Store;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** @template-implements IEventListener<UserDeletedEvent> */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private Store $store,
		private Favorites $favorites,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->store->forgetUser($event->getUser()->getUID());
			$this->favorites->forgetUser($event->getUser()->getUID());
		}
	}
}
