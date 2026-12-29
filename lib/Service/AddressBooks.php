<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Service;

use OCA\DAV\CardDAV\ContactsManager;
use OCP\Constants;
use OCP\Contacts\IManager;
use OCP\IAddressBook;
use OCP\IAddressBookEnabled;
use OCP\IURLGenerator;
use OCP\Server;

/**
 * The contacts that a user may change.
 *
 * @psalm-type Contact = array{book: int, uid: string, name: string, bookName: string, photo: string|null, uri: string, version: string}
 */
class AddressBooks {
	private ?string $loadedFor = null;
	/** @var array<int, IAddressBook> */
	private array $books = [];

	public function __construct(
		private IManager $contacts,
		private IURLGenerator $urls,
	) {
	}

	/**
	 * @param string $pattern part of the name, '' for all contacts
	 * @return list<Contact>
	 */
	public function search(string $userId, string $pattern, ?int $limit = null): array {
		$result = [];
		foreach ($this->books($userId) as $book) {
			array_push($result, ...$this->read($book, $book->search($pattern, ['FN'], $limit === null ? [] : ['limit' => $limit])));
		}
		usort($result, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
		return array_slice($result, 0, $limit);
	}

	/** @return Contact|null */
	public function find(string $userId, int $bookId, string $uid): ?array {
		$book = $this->books($userId)[$bookId] ?? null;
		if ($book === null || $uid === '') {
			return null;
		}
		foreach ($this->read($book, $book->search($uid, ['UID'], ['wildcard' => false])) as $contact) {
			if ($contact['uid'] === $uid) {
				return $contact;
			}
		}
		return null;
	}

	/** @param Contact $contact */
	public function setPhoto(string $userId, array $contact, string $jpeg): void {
		$photo = version_compare($contact['version'], '4.0', '>=')
			? ['PHOTO' => 'data:image/jpeg;base64,' . base64_encode($jpeg)]
			// The address book cannot set the parameters that version 3 needs, unless they are part
			// of the name. The old photo has another name then, so it is removed first.
			: ['PHOTO' => [], 'PHOTO;ENCODING=b;TYPE=JPEG' => base64_encode($jpeg)];
		$this->books($userId)[$contact['book']]->createOrUpdate(['URI' => $contact['uri']] + $photo);
	}

	/** @return list<Contact> */
	private function read(IAddressBook $book, array $cards): array {
		$result = [];
		foreach ($cards as $card) {
			$name = trim((string)($card['FN'] ?? ''));
			$kind = strtolower((string)($card['KIND'] ?? $card['X-ADDRESSBOOKSERVER-KIND'] ?? ''));
			if ($name === '' || $kind === 'group' || !isset($card['UID'])) {
				continue;
			}
			$photo = (string)($card['PHOTO'] ?? '');
			$result[] = [
				'book' => (int)$book->getKey(),
				'uid' => (string)$card['UID'],
				'name' => $name,
				'bookName' => (string)$book->getDisplayName(),
				'photo' => $photo === '' ? null : preg_replace('/^VALUE=uri:/', '', $photo),
				'uri' => (string)$card['URI'],
				'version' => (string)($card['VERSION'] ?? '3.0'),
			];
		}
		return $result;
	}

	/**
	 * Nextcloud only has the address books of the user who is logged in, so a background job
	 * has to load them with the class that Nextcloud itself uses for that.
	 *
	 * @return array<int, IAddressBook>
	 */
	private function books(string $userId): array {
		if ($this->loadedFor === $userId) {
			return $this->books;
		}
		$before = $this->contacts->getUserAddressBooks();
		array_map($this->contacts->unregisterAddressBook(...), $before);
		try {
			Server::get(ContactsManager::class)->setupContactsProvider($this->contacts, $userId, $this->urls);
			$found = $this->contacts->getUserAddressBooks();
		} finally {
			array_map($this->contacts->unregisterAddressBook(...), $this->contacts->getUserAddressBooks());
			array_map($this->contacts->registerAddressBook(...), $before);
		}
		$this->books = [];
		foreach ($found as $book) {
			// Not isWritable(), it allows everything while nobody is logged in
			if (!$book->isSystemAddressBook() && ($book->getPermissions() & Constants::PERMISSION_UPDATE) !== 0
				&& (!$book instanceof IAddressBookEnabled || $book->isEnabled())) {
				$this->books[(int)$book->getKey()] = $book;
			}
		}
		$this->loadedFor = $userId;
		return $this->books;
	}
}
