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
		$queued = 0;
		$found = false;
		foreach (['image', 'video'] as $type) {
			foreach ($folder->searchByMime($type) as $node) {
				$found = true;
				$id = $node->getId();
				if (!isset($known[$id]) || $known[$id]['etag'] !== $node->getEtag()) {
					$this->store->enqueue($userId, $id);
					$queued++;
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
		return $queued;
	}

	/**
	 * Works through the queue.
	 *
	 * @param callable(int $fileId, ?string $error): void|null $progress
	 */
	public function processQueue(int $seconds, ?string $userId = null, ?callable $progress = null): void {
		$end = time() + $seconds;
		$last = 0;
		while (time() < $end && ($item = $this->store->nextInQueue($last, $userId)) !== null) {
			$last = $item['id'];
			$attempts = $this->store->attempts($item['id']);
			// Remove first: a change that arrives during the sync queues the file again
			$this->store->dequeue($item['id']);
			$error = null;
			try {
				$this->syncFile($item['user_id'], $item['file_id'], $item['forced']);
			} catch (\Throwable $e) {
				$error = $e->getMessage() !== '' ? $e->getMessage() : $e::class;
				$this->logger->warning('Could not sync file {file}: {message}', [
					'file' => $item['file_id'], 'message' => $error, 'exception' => $e, 'app' => 'digikamsync',
				]);
				$state = $this->store->state($item['file_id']);
				$this->store->saveState($item['user_id'], $item['file_id'], $state['etag'] ?? '', $state['base'] ?? [], $error);
				$this->store->requeue($item['user_id'], $item['file_id'], true, $attempts + 1);
			}
			if ($progress !== null) {
				$progress($item['file_id'], $error);
			}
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

		$nowAssigned = $this->updateTags($fileId, $user, $assigned, $target);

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
		$this->store->replaceFaces($fileId, $metadata->faces, $metadata->orientation);
		$this->store->saveState($userId, $fileId, $file->getEtag(), $newBase, $error);
	}

	/**
	 * @param array<int, string> $assigned
	 * @param array<string, string> $target
	 * @return array<string, int> lower case path => tag id, as assigned now
	 */
	private function updateTags(int $fileId, IUser $user, array $assigned, array $target): array {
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
		$this->tags->change($fileId, array_values(array_unique($assign)), $unassign);
		return $result;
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
