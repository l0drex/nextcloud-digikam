<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Listener;

use OCA\ProPhoto\Service\ContactLinks;
use OCA\ProPhoto\Service\Favorites;
use OCA\ProPhoto\Service\Store;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** @template-implements IEventListener<UserDeletedEvent> */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private Store $store,
		private Favorites $favorites,
		private ContactLinks $contacts,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->store->forgetUser($event->getUser()->getUID());
			$this->favorites->forgetUser($event->getUser()->getUID());
			$this->contacts->forgetUser($event->getUser()->getUID());
		}
	}
}
