<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

use OCA\FileMetadata\Metadata\Face;
use OCA\FileMetadata\Metadata\Metadata;
use OCA\FileMetadata\Metadata\UnsupportedException;
use OCA\FileMetadata\Metadata\XmpDocument;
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
	private const LOCK = 'filemetadata/queue';

	/** @var array<string, string>|null lower case path => path, see Store::personTags() */
	private ?array $personTags = null;

	public function __construct(
		private IRootFolder $root,
		private IUserManager $users,
		private Settings $settings,
		private TagStore $tags,
		private Store $store,
		private DetailsStore $details,
		private MetadataReader $reader,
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
		foreach (MetadataReader::TYPES as $type) {
			foreach ($folder->searchByMime($type) as $node) {
				if (!$node instanceof File || !MetadataReader::isSupported($node)) {
					continue;
				}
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
					$this->forgetFile($userId, $id);
				}
			}
		}
		$this->store->enqueueAll($userId, $changed);
		return count($changed);
	}

	private function forgetFile(string $userId, int $fileId): void {
		if ($this->store->forgetFile($userId, $fileId)) {
			$this->details->forget($fileId);
		}
	}

	/** Forgets everything that was synced with the settings of this user */
	public function forgetUser(string $userId): void {
		foreach ($this->store->forgetUser($userId) as $fileId) {
			$this->details->forget($fileId);
		}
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
			try {
				$this->store->transaction($run);
			} catch (\Throwable $e) {
				// One file broke the whole batch, find out which
				$this->logger->info('Syncing files one by one', ['exception' => $e, 'app' => 'filemetadata']);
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
				'file' => $fileId, 'message' => $error, 'exception' => $e, 'app' => 'filemetadata',
			]);
			$state = $this->store->state($fileId);
			$this->store->saveState($userId, $fileId, $state['etag'] ?? '', $state['base'] ?? [], $state['details'] ?? false, $error);
			$this->store->requeue($userId, $fileId, true, $attempts + 1);
			return $error;
		}
	}

	public function syncFile(string $userId, int $fileId, bool $force = false): void {
		$user = $this->users->get($userId);
		$file = $user === null ? null : $this->folder($userId)?->getFirstNodeById($fileId);
		if ($user === null || !$file instanceof File || !MetadataReader::isSupported($file)) {
			$this->forgetFile($userId, $fileId);
			return;
		}
		$state = $this->store->state($fileId);
		if (!$force && $state !== null && $state['etag'] === $file->getEtag()) {
			return;
		}
		$this->tags->refresh();

		try {
			$metadata = $this->reader->read($file);
		} catch (UnsupportedException $e) {
			// Nothing can be said about this file, so leave its tags alone
			$this->store->saveState($userId, $fileId, $file->getEtag(), $state['base'] ?? [], $state['details'] ?? false, $e->getMessage());
			return;
		}

		// digiKam creates a tag for every person. Those are shown as people, not as tags.
		$people = $this->people($metadata);
		$this->learn($userId, $people);
		$isPerson = fn (string $path): bool => isset($this->personTags[mb_strtolower($path)]);

		$base = [];
		foreach ($state['base'] ?? [] as $path => $tagId) {
			// Without an id, the app did not add the Nextcloud tag
			if ($tagId !== 0 && !$isPerson((string)$path)) {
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
		// Nextcloud cannot nest tags, so it only gets those of the top level
		$isNested = static fn (string $path): bool => str_contains($path, '/');
		$topLevel = array_filter($inFile, static fn (string $path): bool => !$isNested($path));
		$target = Merger::merge($base, $topLevel, $inCloud);

		[$nowAssigned, $assign, $unassign] = $this->resolveTags($user, $assigned, $target);

		// Remember the tags that came from the file, to remove them once they are gone there
		$newBase = [];
		foreach ($inFile as $key => $path) {
			// The app also shows nested tags, and those that the user may not create in Nextcloud
			$newBase[$path] = isset($topLevel[$key]) ? $nowAssigned[$key] ?? 0 : 0;
		}
		$this->store->transaction(function () use ($userId, $fileId, $file, $state, $metadata, $people, $newBase, $assign, $unassign, $leftover): void {
			$this->tags->change($fileId, $assign, [...$unassign, ...array_keys($leftover)]);
			$this->store->replaceFaces($fileId, $people, $metadata->orientation);
			$this->store->replaceLabels($fileId, $metadata->labels);
			$this->store->saveState($userId, $fileId, $file->getEtag(), $newBase, $metadata->details !== [], null);
			if ($metadata->details !== [] || ($state['details'] ?? false)) {
				$this->details->save($file, $metadata->details);
			}
		});
		// Up to version 0.6, nested tags were Nextcloud tags too
		$nested = array_filter($unassign, static fn (int $id): bool => $isNested($assigned[$id]));
		$this->tags->deleteUnused([...array_keys($leftover), ...$nested]);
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

	/** @return array<string, string> the tags of a file without its people */
	private function customTags(Metadata $metadata): array {
		return array_diff_key(Merger::key($metadata->tags), $this->personTags());
	}

	/**
	 * The faces on a photo with the tags digiKam gave them, and people who are
	 * tagged without a face region.
	 *
	 * @return list<array{0: Face, 1: string|null}>
	 */
	private function people(Metadata $metadata): array {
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
			foreach ($this->store->filesWithTag($path) as $fileId) {
				$this->store->enqueue($userId, $fileId, true);
			}
		}
	}
}
