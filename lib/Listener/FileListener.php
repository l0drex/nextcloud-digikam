<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Listener;

use OCA\FileMetadata\Service\MetadataReader;
use OCA\FileMetadata\Service\Settings;
use OCA\FileMetadata\Service\Store;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<NodeCreatedEvent|NodeWrittenEvent> */
class FileListener implements IEventListener {
	public function __construct(
		private Settings $settings,
		private Store $store,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof NodeCreatedEvent && !$event instanceof NodeWrittenEvent) {
			return;
		}
		try {
			$node = $event->getNode();
			if (!$node instanceof File) {
				return;
			}
			$force = false;
			if (str_ends_with(strtolower($node->getName()), '.xmp')) {
				$parent = $node->getParent();
				$name = substr($node->getName(), 0, -4);
				if (!$parent->nodeExists($name)) {
					return;
				}
				$node = $parent->get($name);
				$force = true;
			}
			if (!$node instanceof File || !MetadataReader::isSupported($node->getMimeType())) {
				return;
			}
			$state = $this->store->state($node->getId());
			// For a new file it is not known yet whose folder it is in, the sync finds out
			foreach ($state !== null ? [$state['user']] : $this->settings->users() as $userId) {
				$this->store->enqueue($userId, $node->getId(), $force);
			}
		} catch (\Throwable $e) {
			// Never let an upload fail because of this app, the hourly check catches up
			$this->logger->warning('Could not queue a file for sync', ['exception' => $e, 'app' => 'filemetadata']);
		}
	}
}
