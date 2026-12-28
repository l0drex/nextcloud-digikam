<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

use OCA\DigikamSync\Metadata\MetadataChange;
use OCA\DigikamSync\Metadata\PhotoMetadata;
use OCA\DigikamSync\Metadata\UnsupportedException;
use OCA\DigikamSync\Metadata\XmpDocument;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class SyncService {
	public function __construct(
		private IRootFolder $root,
		private IUserManager $users,
		private Settings $settings,
		private TagStore $tags,
		private Store $store,
		private PhotoFile $photos,
		private LoggerInterface $logger,
	) {
	}

	/** The folder the user chose, null while sync is off or the folder is unavailable */
	public function folder(string $userId): ?Folder {
		$path = $this->settings->folder($userId);
		if ($path === '') {
			return null;
		}
		try {
			$node = $this->root->getUserFolder($userId)->get($path);
			return $node instanceof Folder ? $node : null;
		} catch (NotFoundException) {
			return null;
		}
	}

	/** Queues everything that changed since the last sync. Returns the number of files queued. */
	public function crawl(string $userId): int {
		$folder = $this->folder($userId);
		if ($folder === null) {
			return 0;
		}
		$known = $this->store->etags();
		$changed = [];
		$found = false;
		foreach (['image', 'video'] as $type) {
			foreach ($folder->searchByMime($type) as $node) {
				$found = true;
				$id = $node->getId();
				if (!isset($known[$id]) || $known[$id]['etag'] !== $node->getEtag()) {
					$changed[] = $id;
				}
				unset($known[$id]);
			}
		}
		// If nothing at all was found, a disk is probably not mounted
		if ($found) {
			foreach ($known as $id => $row) {
				if ($row['user'] === $userId) {
					$this->store->forgetFile($userId, $id);
				}
			}
		}
		$this->store->enqueueAll($userId, $changed);
		return count($changed);
	}

	/**
	 * Works through the queue.
	 *
	 * @param callable(int $fileId, ?string $error): void|null $progress
	 */
	public function processQueue(int $seconds, ?string $userId = null, ?callable $progress = null): void {
		$end = time() + $seconds;
		$maxId = $this->store->lastQueueId();
		while (time() < $end && ($items = $this->store->claim($maxId, $userId)) !== []) {
			$run = function () use ($items, $progress): void {
				foreach ($items as $item) {
					$error = $this->trySyncFile($item['userId'], $item['fileId'], $item['forced'], $item['attempts']);
					if ($progress !== null) {
						$progress($item['fileId'], $error);
					}
				}
			};
			// Photos must not be written inside a transaction, it could be rolled back
			$mayWrite = array_filter($items, fn (array $item): bool => $this->settings->writeBack($item['userId'])) !== [];
			if ($mayWrite) {
				$run();
				continue;
			}
			try {
				$this->store->transaction($run);
			} catch (\Throwable $e) {
				// One file broke the whole batch, find out which
				$this->logger->info('Syncing files one by one', ['exception' => $e, 'app' => 'digikamsync']);
				$run();
			}
		}
	}

	/** @return string|null what went wrong */
	private function trySyncFile(string $userId, int $fileId, bool $force, int $attempts): ?string {
		try {
			$this->syncFile($userId, $fileId, $force);
			return null;
		} catch (\Throwable $e) {
			$error = $e->getMessage() !== '' ? $e->getMessage() : $e::class;
			$this->logger->warning('Could not sync file {file}: {message}', [
				'file' => $fileId, 'message' => $error, 'exception' => $e, 'app' => 'digikamsync',
			]);
			$state = $this->store->state($fileId);
			$this->store->saveState($userId, $fileId, $state['etag'] ?? '', $state['base'] ?? [], $error);
			$this->store->requeue($userId, $fileId, true, $attempts + 1);
			return $error;
		}
	}

	public function syncFile(string $userId, int $fileId, bool $force = false): void {
		$user = $this->users->get($userId);
		$file = $user === null ? null : $this->folder($userId)?->getFirstNodeById($fileId);
		if ($user === null || !$file instanceof File || !PhotoFile::isSupported($file->getMimeType())) {
			$this->store->forgetFile($userId, $fileId);
			return;
		}
		$state = $this->store->state($fileId);
		if (!$force && $state !== null && $state['etag'] === $file->getEtag()) {
			return;
		}
		$this->tags->refresh();

		$twoWay = $this->settings->writeBack($userId);
		$withLabels = $this->settings->labels($userId);
		$metadata = null;
		$error = null;
		try {
			$metadata = $this->photos->read($file);
		} catch (UnsupportedException $e) {
			// Nothing can be said about this file, so leave its tags alone
			$this->store->saveState($userId, $fileId, $file->getEtag(), $state['base'] ?? [], $e->getMessage());
			return;
		}

		$base = [];
		foreach ($state['base'] ?? [] as $path => $tagId) {
			// A tag deleted from Nextcloud as a whole must not empty the photos. It comes back.
			if ($this->tags->exists($tagId)) {
				$base[mb_strtolower((string)$path)] = (string)$path;
			}
		}
		$inFile = Merger::key($metadata->paths($withLabels));
		$assigned = $this->tags->assigned($fileId, $user);
		if (!$withLabels) {
			$assigned = array_filter($assigned, static fn (string $p): bool => \OCA\DigikamSync\Metadata\Labels::fromPath($p) === null);
		}
		$inCloud = Merger::key(array_values($assigned));
		$target = Merger::merge($base, $inFile, $inCloud, $twoWay);

		if ($twoWay) {
			$faces = $this->pendingFaces($fileId, $metadata);
			$target = $this->applyFaceTags($faces, $metadata, $target);
			$change = new MetadataChange(
				array_values(array_diff_key($target, $inFile)),
				array_values(array_diff_key($inFile, $target)),
				$faces,
			);
			if (!$change->isEmpty()) {
				if ($this->photos->canWrite($file)) {
					try {
						$metadata = $this->photos->write($file, $change);
						$file = $this->folder($userId)?->getFirstNodeById($fileId) ?? $file;
						$inFile = Merger::key($metadata->paths($withLabels));
					} catch (UnsupportedException $e) {
						$error = $e->getMessage();
					}
				} else {
					$error = 'Tags changed in Nextcloud cannot be written to this file';
				}
			}
		}

		[$nowAssigned, $assign, $unassign] = $this->resolveTags($user, $assigned, $target);

		// Remember only what both sides really have. Everything else is still open.
		$newBase = [];
		foreach ($inFile as $key => $path) {
			if (isset($nowAssigned[$key])) {
				$newBase[$path] = $nowAssigned[$key];
			} elseif ($twoWay && isset($base[$key]) && !isset($target[$key])) {
				// Removed in Nextcloud, but the file could not be changed
				$newBase[$path] = $this->baseId($state['base'] ?? [], (string)$key);
			}
		}
		$this->store->transaction(function () use ($userId, $fileId, $file, $metadata, $newBase, $error, $assign, $unassign): void {
			$this->tags->change($fileId, $assign, $unassign);
			$this->store->replaceFaces($fileId, $metadata->faces, $metadata->orientation);
			$this->store->saveState($userId, $fileId, $file->getEtag(), $newBase, $error);
		});
	}

	/**
	 * @param array<int, string> $assigned
	 * @param array<string, string> $target
	 * @return array{0: array<string, int>, 1: list<int>, 2: list<int>} lower case path => tag id
	 *     as it will be, tags to assign, tags to unassign
	 */
	private function resolveTags(IUser $user, array $assigned, array $target): array {
		$result = $assign = $unassign = [];
		foreach ($assigned as $id => $path) {
			$key = mb_strtolower($path);
			if (isset($target[$key])) {
				$result[$key] = $id;
			} else {
				$unassign[] = $id;
			}
		}
		foreach (array_diff_key($target, $result) as $key => $path) {
			$id = $this->tags->ensure($path, $user);
			if ($id !== null) {
				$assign[] = $id;
				$result[$key] = $id;
			}
		}
		return [$result, array_values(array_unique($assign)), $unassign];
	}

	/** @param array<string, int> $base */
	private function baseId(array $base, string $key): int {
		foreach ($base as $path => $id) {
			if (mb_strtolower((string)$path) === $key) {
				return $id;
			}
		}
		throw new \LogicException('Tag is not part of the last sync');
	}

	/** @return list<array{0: \OCA\DigikamSync\Metadata\Face, 1: string}> edits whose region is still in the file */
	private function pendingFaces(int $fileId, PhotoMetadata $metadata): array {
		$changes = [];
		foreach ($this->store->faces($fileId) as $row) {
			if ($row['pending'] === 0) {
				continue;
			}
			foreach ($metadata->faces as $face) {
				if ($face->name === $row['face']->name && $face->sameRegion($row['face'])) {
					$changes[] = [$face, $row['pending'] === Store::REMOVE ? '' : $row['newName']];
					break;
				}
			}
		}
		return $changes;
	}

	/**
	 * digiKam also tags a photo with the people on it, so the tags follow the faces.
	 *
	 * @param list<array{0: \OCA\DigikamSync\Metadata\Face, 1: string}> $changes
	 * @param array<string, string> $target
	 * @return array<string, string>
	 */
	private function applyFaceTags(array $changes, PhotoMetadata $metadata, array $target): array {
		if ($changes === []) {
			return $target;
		}
		$remaining = [];
		foreach ($metadata->faces as $face) {
			$name = $face->name;
			foreach ($changes as [$changed, $newName]) {
				if ($changed === $face) {
					$name = $newName;
				}
			}
			$remaining[] = mb_strtolower($name);
		}
		foreach ($changes as [$face, $newName]) {
			$oldPath = null;
			if ($face->name !== '') {
				foreach ($target as $key => $path) {
					if (mb_strtolower(XmpDocument::leaf($path)) === mb_strtolower($face->name)) {
						$oldPath = $path;
						if (!in_array(mb_strtolower($face->name), $remaining, true)) {
							unset($target[$key]);
						}
						break;
					}
				}
			}
			if ($newName === '') {
				continue;
			}
			$newPath = $this->tags->findByLeaf($newName);
			if ($newPath === null) {
				$sibling = $oldPath ?? $this->anyPersonPath($metadata);
				$parent = $sibling !== null && str_contains($sibling, '/') ? substr($sibling, 0, (int)strrpos($sibling, '/')) : 'People';
				$newPath = $parent . '/' . $newName;
			}
			$target[mb_strtolower($newPath)] ??= $newPath;
		}
		return $target;
	}

	private function anyPersonPath(PhotoMetadata $metadata): ?string {
		foreach ($metadata->faces as $face) {
			if ($face->name !== '' && ($path = $this->tags->findByLeaf($face->name)) !== null) {
				return $path;
			}
		}
		return null;
	}
}
