<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Listener;

use OCA\DigikamSync\Service\Store;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** @template-implements IEventListener<UserDeletedEvent> */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private Store $store,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->store->forgetUser($event->getUser()->getUID());
		}
	}
}
