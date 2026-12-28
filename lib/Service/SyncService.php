<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

use OCA\DigikamSync\Metadata\Face;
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
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

class SyncService {
	private const LOCK = 'digikamsync/queue';

	/** @var array<string, string>|null lower case path => path, see Store::personTags() */
	private ?array $personTags = null;

	public function __construct(
		private IRootFolder $root,
		private IUserManager $users,
		private Settings $settings,
		private TagStore $tags,
		private Store $store,
		private PhotoFile $photos,
		private LoggerInterface $logger,
		private ILockingProvider $locks,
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
	 * Works through the queue. Only one process does so at a time: several would
	 * not know which person tags the others found.
	 *
	 * @param callable(int $fileId, ?string $error): void|null $progress
	 * @return bool false if another process is already at it
	 */
	public function processQueue(int $seconds, ?string $userId = null, ?callable $progress = null): bool {
		try {
			$this->locks->acquireLock(self::LOCK, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return false;
		}
		try {
			$this->personTags = null;
			$this->workOffQueue($seconds, $userId, $progress);
			return true;
		} finally {
			$this->locks->releaseLock(self::LOCK, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function workOffQueue(int $seconds, ?string $userId, ?callable $progress): void {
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
		$metadata = null;
		$error = null;
		try {
			$metadata = $this->photos->read($file);
		} catch (UnsupportedException $e) {
			// Nothing can be said about this file, so leave its tags alone
			$this->store->saveState($userId, $fileId, $file->getEtag(), $state['base'] ?? [], $e->getMessage());
			return;
		}

		// digiKam creates a tag for every person. Those are shown as people, not as tags.
		$people = $this->people($metadata);
		$this->learn($userId, $people);
		$isPerson = fn (string $path): bool => isset($this->personTags[mb_strtolower($path)]);

		$base = [];
		foreach ($state['base'] ?? [] as $path => $tagId) {
			// A tag deleted from Nextcloud as a whole must not empty the photos. It comes back.
			if ($this->tags->exists($tagId) && !$isPerson((string)$path)) {
				$base[mb_strtolower((string)$path)] = (string)$path;
			}
		}
		$inFile = $this->customTags($metadata);
		$assigned = $this->tags->assigned($fileId, $user);
		$leftover = $this->tagsOfVersion1($assigned, $state['base'] ?? [], $inFile);
		$assigned = array_filter(
			array_diff_key($assigned, $leftover),
			static fn (string $path): bool => !$isPerson($path),
		);
		$inCloud = Merger::key(array_values($assigned));
		$target = Merger::merge($base, $inFile, $inCloud, $twoWay);

		if ($twoWay) {
			$faces = $this->pendingFaces($fileId, $people);
			[$addPeople, $removePeople] = $this->changePersonTags($faces, $people);
			$change = new MetadataChange(
				[...array_values(array_diff_key($target, $inFile)), ...$addPeople],
				[...array_values(array_diff_key($inFile, $target)), ...$removePeople],
				// People without a region only have a tag
				array_values(array_filter($faces, static fn (array $f): bool => $f[0]->w > 0)),
				$this->store->pendingLabels($fileId, $metadata->labels),
			);
			if (!$change->isEmpty()) {
				if ($this->photos->canWrite($file)) {
					try {
						$metadata = $this->photos->write($file, $change);
						$file = $this->folder($userId)?->getFirstNodeById($fileId) ?? $file;
						$people = $this->people($metadata);
						$this->learn($userId, $people);
						$inFile = $this->customTags($metadata);
					} catch (UnsupportedException $e) {
						$error = $e->getMessage();
					}
				} else {
					$error = 'Changes made in Nextcloud cannot be written to this file';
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
		$this->store->transaction(function () use ($userId, $fileId, $file, $metadata, $people, $newBase, $error, $assign, $unassign, $leftover): void {
			$this->tags->change($fileId, $assign, [...$unassign, ...array_keys($leftover)]);
			$this->store->replaceFaces($fileId, $people, $metadata->orientation);
			$this->store->replaceLabels($fileId, $metadata->labels);
			$this->store->saveState($userId, $fileId, $file->getEtag(), $newBase, $error);
		});
		$this->tags->deleteUnused(array_keys($leftover));
	}

	/**
	 * Version 0.1 also created Nextcloud tags for people and labels. Person tags
	 * that a user assigned are left alone.
	 *
	 * @param array<int, string> $assigned tag id => path
	 * @param array<string, int> $base path => tag id
	 * @param array<string, string> $inFile
	 * @return array<int, string> those of the assigned tags that have to go
	 */
	private function tagsOfVersion1(array $assigned, array $base, array $inFile): array {
		return array_filter($assigned, function (string $path, int $id) use ($base, $inFile): bool {
			$key = mb_strtolower($path);
			return (isset($this->personTags()[$key]) && in_array($id, $base, true))
				|| (!isset($inFile[$key]) && preg_match('#^digikam/(rating/[1-5]|color/[a-z]+|pick/[a-z]+)$#', $key));
		}, ARRAY_FILTER_USE_BOTH);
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

	/** @return array<string, string> the tags of a photo without its people */
	private function customTags(PhotoMetadata $metadata): array {
		return array_diff_key(Merger::key($metadata->tags), $this->personTags());
	}

	/**
	 * The faces on a photo with the tags digiKam gave them, and people who are
	 * tagged without a face region.
	 *
	 * @return list<array{0: Face, 1: string|null}>
	 */
	private function people(PhotoMetadata $metadata): array {
		$tags = Merger::key($metadata->tags);
		$known = array_intersect_key($tags, $this->personTags());
		$result = $used = [];
		foreach ($metadata->faces as $face) {
			$path = null;
			// A place can be called like a person, so look at known person tags first
			foreach ($face->name === '' ? [] : $known + $tags as $key => $candidate) {
				if (mb_strtolower(XmpDocument::leaf($candidate)) === mb_strtolower($face->name)) {
					$path = $candidate;
					$used[$key] = true;
					break;
				}
			}
			$result[] = [$face, $path];
		}
		foreach (array_diff_key($known, $used) as $path) {
			$result[] = [new Face(XmpDocument::leaf($path), 0, 0, 0, 0), $path];
		}
		return $result;
	}

	/** @return array<string, string> */
	private function personTags(): array {
		return $this->personTags ??= $this->store->personTags();
	}

	/**
	 * Remembers person tags. If one was taken for a custom tag so far, the photos
	 * that have it are synced again.
	 *
	 * @param list<array{0: Face, 1: string|null}> $people
	 */
	private function learn(string $userId, array $people): void {
		foreach ($people as [, $path]) {
			$key = $path === null ? '' : mb_strtolower($path);
			if ($path === null || isset($this->personTags()[$key])) {
				continue;
			}
			$this->personTags[$key] = $path;
			foreach ($this->tags->files($path) as $fileId) {
				if ($this->store->state($fileId) !== null) {
					$this->store->enqueue($userId, $fileId, true);
				}
			}
		}
	}

	/**
	 * @param list<array{0: Face, 1: string|null}> $people
	 * @return list<array{0: Face, 1: string}> edits of people who are still on the photo, with the new name
	 */
	private function pendingFaces(int $fileId, array $people): array {
		$changes = [];
		foreach ($this->store->faces($fileId) as $row) {
			if ($row['pending'] === 0) {
				continue;
			}
			foreach ($people as [$face]) {
				if ($face->name === $row['face']->name && $face->sameRegion($row['face'])) {
					$changes[] = [$face, $row['pending'] === Store::REMOVE ? '' : $row['newName']];
					break;
				}
			}
		}
		return $changes;
	}

	/**
	 * The person tags have to follow the names.
	 *
	 * @param list<array{0: Face, 1: string}> $changes
	 * @param list<array{0: Face, 1: string|null}> $people
	 * @return array{0: list<string>, 1: list<string>} tags to add and to remove
	 */
	private function changePersonTags(array $changes, array $people): array {
		$before = $after = [];
		foreach ($people as [$face, $path]) {
			$name = $face->name;
			foreach ($changes as [$changed, $newName]) {
				if ($changed === $face) {
					if ($newName !== '') {
						$new = $this->personTag($newName, $path);
						$after[mb_strtolower($new)] = $new;
					}
					$name = null;
				}
			}
			if ($path !== null) {
				$before[mb_strtolower($path)] = $path;
				if ($name !== null) {
					$after[mb_strtolower($path)] = $path;
				}
			}
		}
		return [array_values(array_diff_key($after, $before)), array_values(array_diff_key($before, $after))];
	}

	/** The person's tag, or a new one next to the other people */
	private function personTag(string $name, ?string $sibling): string {
		foreach ($this->personTags() as $path) {
			if (mb_strtolower(XmpDocument::leaf($path)) === mb_strtolower($name)) {
				return $path;
			}
		}
		$sibling ??= array_values($this->personTags())[0] ?? 'People/';
		$slash = strrpos($sibling, '/');
		return $slash === false ? $name : substr($sibling, 0, $slash + 1) . $name;
	}
}
