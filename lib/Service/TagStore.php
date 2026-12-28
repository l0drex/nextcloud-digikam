<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagAlreadyExistsException;
use OCP\SystemTag\TagCreationForbiddenException;

/** digiKam tag paths as Nextcloud tags. */
class TagStore {
	private const MAX_BYTES = 64;

	/** @var array<int, ISystemTag>|null */
	private ?array $tags = null;
	/** @var array<string, int> lower case path => tag id */
	private array $ids = [];
	/** @var array<int, string> */
	private array $paths = [];
	/** Set while this app changes tags itself, so the listener ignores it */
	private bool $busy = false;

	public function __construct(
		private ISystemTagManager $manager,
		private ISystemTagObjectMapper $mapper,
		private IDBConnection $db,
	) {
	}

	public function isBusy(): bool {
		return $this->busy;
	}

	/** Tags may have changed since the last file */
	public function refresh(): void {
		$this->tags = null;
	}

	/** @return array<int, string> tag id => path, only tags that the user could assign */
	public function assigned(int $fileId, IUser $user): array {
		$this->load();
		$result = [];
		foreach ($this->mapper->getTagIdsForObjects([(string)$fileId], 'files')[(string)$fileId] ?? [] as $id) {
			$tag = $this->tags[(int)$id] ?? null;
			if ($tag !== null && $this->usable($tag, $user)) {
				$result[(int)$id] = $this->paths[(int)$id];
			}
		}
		return $result;
	}

	public function exists(int $tagId): bool {
		$this->load();
		return isset($this->tags[$tagId]);
	}

	/** @return int|null the tag's id, null if the user may not use or create it */
	public function ensure(string $path, IUser $user): ?int {
		$this->load();
		$key = mb_strtolower($path);
		if (!isset($this->ids[$key])) {
			try {
				$tag = $this->manager->createTag($this->tagName($path), true, true, $user);
			} catch (TagCreationForbiddenException) {
				return null;
			} catch (TagAlreadyExistsException) {
				// Created by another process, or hidden behind a normalised name
				$this->refresh();
				$this->load();
				$id = $this->ids[$key] ?? $this->ids[mb_strtolower($this->tagName($path))] ?? null;
				return $id !== null && $this->usable($this->tags[$id], $user) ? $id : null;
			}
			$id = (int)$tag->getId();
			if ($tag->getName() !== $path) {
				$this->saveAlias($id, $tag->getName(), $path);
			}
			$this->index($id, $tag, $path);
		}
		$id = $this->ids[$key];
		return $this->usable($this->tags[$id], $user) ? $id : null;
	}

	/**
	 * @param list<int> $assign
	 * @param list<int> $unassign
	 */
	public function change(int $fileId, array $assign, array $unassign): void {
		$this->busy = true;
		try {
			if ($assign !== []) {
				$this->mapper->assignTags((string)$fileId, 'files', array_map('strval', $assign));
			}
			if ($unassign !== []) {
				$this->mapper->unassignTags((string)$fileId, 'files', array_map('strval', $unassign));
			}
		} finally {
			$this->busy = false;
		}
	}

	/** @return list<int> files that have this tag */
	public function files(string $path): array {
		$this->load();
		$id = $this->ids[mb_strtolower($path)] ?? null;
		return $id === null ? [] : array_map('intval', $this->mapper->getObjectIdsForTags((string)$id, 'files'));
	}

	/** @param list<int> $tagIds */
	public function deleteUnused(array $tagIds): void {
		foreach ($tagIds as $id) {
			if ($this->mapper->getObjectIdsForTags((string)$id, 'files', 1) === []) {
				$this->manager->deleteTags((string)$id);
				$this->refresh();
			}
		}
	}

	private function usable(ISystemTag $tag, IUser $user): bool {
		return $tag->isUserVisible() && $this->manager->canUserAssignTag($tag, $user);
	}

	private function load(): void {
		if ($this->tags !== null) {
			return;
		}
		$this->tags = $this->ids = $this->paths = [];
		$aliases = [];
		$query = $this->db->getQueryBuilder();
		$result = $query->select('tag_id', 'tag_name', 'path')->from('digikamsync_alias')->executeQuery();
		while ($row = $result->fetch()) {
			$aliases[(int)$row['tag_id']] = $row;
		}
		$result->closeCursor();
		foreach ($this->manager->getAllTags() as $tag) {
			$id = (int)$tag->getId();
			$alias = $aliases[$id] ?? null;
			// If someone renamed the tag, the new name counts
			$path = $alias !== null && $alias['tag_name'] === $tag->getName() ? $alias['path'] : trim($tag->getName(), '/');
			$this->index($id, $tag, $path);
		}
	}

	private function index(int $id, ISystemTag $tag, string $path): void {
		$this->tags[$id] = $tag;
		$this->paths[$id] = $path;
		// The same name can exist as a hidden tag too, prefer the visible one
		$key = mb_strtolower($path);
		if (!isset($this->ids[$key]) || $tag->isUserVisible()) {
			$this->ids[$key] = $id;
		}
	}

	private function tagName(string $path): string {
		if (strlen($path) <= self::MAX_BYTES) {
			return $path;
		}
		// Nextcloud would cut the name. The end is the telling part, the hash keeps it unique.
		$suffix = ' #' . substr(hash('sha256', mb_strtolower($path)), 0, 6);
		$room = self::MAX_BYTES - strlen($suffix) - strlen('…');
		$end = $path;
		while (strlen($end) > $room) {
			$end = mb_substr($end, 1);
		}
		return '…' . $end . $suffix;
	}

	private function saveAlias(int $id, string $name, string $path): void {
		$query = $this->db->getQueryBuilder();
		$query->delete('digikamsync_alias')
			->where($query->expr()->eq('tag_id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$query = $this->db->getQueryBuilder();
		$query->insert('digikamsync_alias')->values([
			'tag_id' => $query->createNamedParameter($id, IQueryBuilder::PARAM_INT),
			'tag_name' => $query->createNamedParameter($name),
			'path' => $query->createNamedParameter($path),
		])->executeStatement();
	}
}
