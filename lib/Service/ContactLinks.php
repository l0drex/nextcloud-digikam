<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Service;

use OCA\ProPhoto\AppInfo\Application;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Links people to contacts, separately for every user.
 *
 * A contact without a photo gets the latest face of the person, once: a photo that
 * the user removes afterwards does not come back, and an existing one is never
 * replaced unless the user chooses a face.
 */
class ContactLinks {
	private const OUTDATED = 'contacts_outdated';
	private const TABLE = 'prophoto_contacts';
	/** How many faces to try if Nextcloud cannot show some of the photos */
	private const ATTEMPTS = 5;

	public function __construct(
		private AddressBooks $books,
		private LibraryService $library,
		private FaceImage $images,
		private Settings $settings,
		private IUserManager $users,
		private IDBConnection $db,
		private IAppConfig $config,
		private LoggerInterface $logger,
	) {
	}

	/** Have the next run() look for contacts and missing photos */
	public function markOutdated(): void {
		$this->config->setValueBool(Application::APP_ID, self::OUTDATED, true);
	}

	public function run(): void {
		$this->config->clearCache();
		if (!$this->config->getValueBool(Application::APP_ID, self::OUTDATED)) {
			return;
		}
		$this->config->setValueBool(Application::APP_ID, self::OUTDATED, false);
		$automatic = $this->settings->usersWithContacts();
		foreach (array_unique([...$automatic, ...$this->usersWithoutPhotos()]) as $userId) {
			try {
				if (!$this->users->userExists($userId)) {
					$this->forgetUser($userId);
					continue;
				}
				if (in_array($userId, $automatic, true)) {
					$this->linkByName($userId);
				}
				$this->addPhotos($userId);
			} catch (\Throwable $e) {
				$this->logger->warning('Could not update the contacts of {user}', ['user' => $userId, 'exception' => $e, 'app' => Application::APP_ID]);
			}
		}
	}

	/** The contact that a person is linked to, null if there is none (any more) */
	public function contact(string $userId, string $person): ?array {
		$link = $this->links($userId)[$person] ?? null;
		return $link === null ? null : $this->books->find($userId, $link['book'], $link['uid']);
	}

	/** @return bool false if the person or the contact does not exist */
	public function link(string $userId, string $person, int $book, string $uid): bool {
		$contact = $this->books->find($userId, $book, $uid);
		if ($person === '' || $contact === null || $this->library->photosOfPerson($userId, $person) === []) {
			return false;
		}
		$this->save($userId, $person, $book, $uid);
		$this->addPhoto($userId, $person, $contact);
		return true;
	}

	/** Also keeps the person from being linked by name again */
	public function unlink(string $userId, string $person): void {
		$this->save($userId, $person, 0, null);
	}

	/**
	 * @return bool false if there is no such face or contact
	 * @throws \Exception if Nextcloud cannot show the photo
	 */
	public function choosePhoto(string $userId, string $person, int $faceId): bool {
		$contact = $this->contact($userId, $person);
		foreach ($contact === null ? [] : $this->library->facesOfPerson($userId, $person) as $face) {
			if ($face['id'] === $faceId) {
				$this->setPhoto($userId, $person, $contact, $face);
				return true;
			}
		}
		return false;
	}

	public function forgetUser(string $userId): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->executeStatement();
	}

	/** Links people to contacts with exactly the same name, unless there are several */
	private function linkByName(string $userId): void {
		$links = $this->links($userId);
		$existing = $byName = [];
		foreach ($this->books->search($userId, '') as $contact) {
			$existing[$contact['book'] . '/' . $contact['uid']] = true;
			$byName[mb_strtolower($contact['name'])][] = $contact;
		}
		$used = [];
		foreach ($links as $link) {
			$used[$link['book'] . '/' . $link['uid']] = true;
		}
		foreach (array_unique(array_column($this->library->visibleFaces($userId), 'name')) as $person) {
			$matches = $byName[mb_strtolower(trim($person))] ?? [];
			$link = $links[$person] ?? null;
			// The user removed the link, or the contact is still there
			if (count($matches) !== 1 || ($link !== null && ($link['book'] === 0 || isset($existing[$link['book'] . '/' . $link['uid']])))) {
				continue;
			}
			$key = $matches[0]['book'] . '/' . $matches[0]['uid'];
			if (!isset($used[$key])) {
				$used[$key] = true;
				$this->save($userId, $person, $matches[0]['book'], $matches[0]['uid']);
			}
		}
	}

	private function addPhotos(string $userId): void {
		foreach ($this->links($userId) as $person => $link) {
			if ($link['book'] === 0 || $link['hasPhoto']) {
				continue;
			}
			$contact = $this->books->find($userId, $link['book'], $link['uid']);
			if ($contact !== null) {
				$this->addPhoto($userId, (string)$person, $contact);
			}
		}
	}

	/** Uses the latest face if the contact has no photo. Without a usable face, the next run tries again. */
	private function addPhoto(string $userId, string $person, array $contact): void {
		if ($contact['photo'] !== null) {
			$this->markDone($userId, $person);
			return;
		}
		foreach (array_slice($this->library->facesOfPerson($userId, $person), 0, self::ATTEMPTS) as $face) {
			try {
				$this->setPhoto($userId, $person, $contact, $face);
				return;
			} catch (\Exception $e) {
				$this->logger->info('Could not use a face of file {file} for a contact', ['file' => $face['fileId'], 'exception' => $e, 'app' => Application::APP_ID]);
			}
		}
	}

	private function setPhoto(string $userId, string $person, array $contact, array $face): void {
		$file = $this->library->file($userId, $face['fileId']) ?? throw new \RuntimeException('The photo is not available');
		$this->books->setPhoto($userId, $contact, $this->images->jpeg($file, $face));
		$this->markDone($userId, $person);
	}

	private function markDone(string $userId, string $person): void {
		$query = $this->db->getQueryBuilder();
		$query->update(self::TABLE)->set('has_photo', $query->createNamedParameter(1, IQueryBuilder::PARAM_INT));
		$this->wherePerson($query, $userId, $person)->executeStatement();
	}

	private function save(string $userId, string $person, int $book, ?string $uid): void {
		$this->db->insertIgnoreConflict(self::TABLE, ['user_id' => $userId, 'name' => $person]);
		$query = $this->db->getQueryBuilder();
		$query->update(self::TABLE)
			->set('book_id', $query->createNamedParameter($book, IQueryBuilder::PARAM_INT))
			->set('contact_uid', $query->createNamedParameter($uid))
			->set('has_photo', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT));
		$this->wherePerson($query, $userId, $person)->executeStatement();
	}

	private function wherePerson(IQueryBuilder $query, string $userId, string $person): IQueryBuilder {
		return $query->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('name', $query->createNamedParameter($person)));
	}

	/** @return array<array{book: int, uid: string, hasPhoto: bool}> by name of the person, book 0 if the user removed the link */
	private function links(string $userId): array {
		$query = $this->db->getQueryBuilder();
		$result = $query->select('name', 'book_id', 'contact_uid', 'has_photo')->from(self::TABLE)
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))->executeQuery();
		$links = [];
		while ($row = $result->fetch()) {
			$links[(string)$row['name']] = ['book' => (int)$row['book_id'], 'uid' => (string)$row['contact_uid'], 'hasPhoto' => (int)$row['has_photo'] === 1];
		}
		$result->closeCursor();
		return $links;
	}

	/** @return list<string> users with a linked contact that may still need a photo */
	private function usersWithoutPhotos(): array {
		$query = $this->db->getQueryBuilder();
		$result = $query->selectDistinct('user_id')->from(self::TABLE)
			->where($query->expr()->eq('has_photo', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->neq('book_id', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$users = [];
		while ($row = $result->fetch()) {
			$users[] = (string)$row['user_id'];
		}
		$result->closeCursor();
		return $users;
	}
}
