<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Controller;

use OCA\ProPhoto\AppInfo\Application;
use OCA\ProPhoto\BackgroundJob\CrawlUserJob;
use OCA\ProPhoto\Service\AddressBooks;
use OCA\ProPhoto\Service\ContactLinks;
use OCA\ProPhoto\Service\EmbeddedThumbnail;
use OCA\ProPhoto\Service\Favorites;
use OCA\ProPhoto\Service\LibraryService;
use OCA\ProPhoto\Service\PhotosBridge;
use OCA\ProPhoto\Service\Settings;
use OCA\ProPhoto\Service\Store;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class ApiController extends Controller {
	public function __construct(
		IRequest $request,
		private string $userId,
		private Settings $settings,
		private Store $store,
		private LibraryService $library,
		private PhotosBridge $photos,
		private Favorites $favorites,
		private ContactLinks $contacts,
		private AddressBooks $books,
		private EmbeddedThumbnail $thumbnails,
		private IRootFolder $root,
		private IJobList $jobs,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/settings')]
	public function getSettings(): JSONResponse {
		return new JSONResponse([
			'folder' => $this->settings->folder($this->userId),
			'photosApp' => $this->settings->photosApp($this->userId),
			'favorites' => $this->settings->favorites($this->userId),
			'contacts' => $this->settings->contacts($this->userId),
			'photosAppProblem' => $this->photos->problem(),
			'status' => $this->store->status($this->userId),
		]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/settings')]
	public function saveSettings(string $folder, bool $photosApp = false, bool $favorites = false, bool $contacts = false): JSONResponse {
		$folder = trim($folder, "/ \t");
		if ($folder !== '') {
			try {
				$node = $this->root->getUserFolder($this->userId)->get($folder);
			} catch (NotFoundException) {
				$node = null;
			}
			if (!$node instanceof Folder) {
				return $this->error('This folder does not exist');
			}
			$folder = '/' . $folder;
		}
		$this->settings->save($this->userId, $folder, $photosApp, $favorites, $contacts);
		$this->photos->markOutdated();
		$this->favorites->markOutdated();
		$this->contacts->markOutdated();
		if ($folder === '') {
			$this->store->forgetUser($this->userId);
		} else {
			$this->jobs->add(CrawlUserJob::class, ['user' => $this->userId]);
		}
		return $this->getSettings();
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/sync')]
	public function sync(): JSONResponse {
		$this->jobs->add(CrawlUserJob::class, ['user' => $this->userId]);
		return new JSONResponse([], Http::STATUS_ACCEPTED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/images')]
	public function images(): JSONResponse {
		return new JSONResponse($this->library->images($this->userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/people')]
	public function people(): JSONResponse {
		return new JSONResponse($this->library->people($this->userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/people/photos')]
	public function photosOfPerson(string $name): JSONResponse {
		return new JSONResponse($this->library->grouped($this->library->photosOfPerson($this->userId, $name)));
	}

	/** The faces to choose a contact photo from, the latest first */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/people/faces')]
	public function facesOfPerson(string $name): JSONResponse {
		return new JSONResponse($this->library->facesOfPerson($this->userId, $name));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/contacts')]
	public function searchContacts(string $search = ''): JSONResponse {
		return new JSONResponse($this->books->search($this->userId, $search, 30));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/people/contact')]
	public function contact(string $name): JSONResponse {
		return new JSONResponse(['contact' => $this->contacts->contact($this->userId, $name)]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/people/contact')]
	public function linkContact(string $name, int $book, string $uid): JSONResponse {
		if (!$this->contacts->link($this->userId, $name, $book, $uid)) {
			return $this->error('This contact is not available', Http::STATUS_NOT_FOUND);
		}
		return $this->contact($name);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/people/contact')]
	public function unlinkContact(string $name): JSONResponse {
		$this->contacts->unlink($this->userId, $name);
		return $this->contact($name);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/people/contact/photo')]
	public function chooseContactPhoto(string $name, int $faceId): JSONResponse {
		try {
			if (!$this->contacts->choosePhoto($this->userId, $name, $faceId)) {
				return $this->error('This face is not available any more. Reload the page and try again.', Http::STATUS_NOT_FOUND);
			}
		} catch (\Exception $e) {
			$this->logger->warning('Could not set the photo of a contact', ['exception' => $e, 'app' => Application::APP_ID]);
			return $this->error('This photo cannot be used for a contact.');
		}
		return $this->contact($name);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/labels')]
	public function labels(): JSONResponse {
		return new JSONResponse(array_map(static fn (array $counts): object => (object)$counts, $this->library->labels($this->userId)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/labels/{kind}/{value}', requirements: ['value' => '\d+'])]
	public function photosWithLabel(string $kind, int $value): JSONResponse {
		return new JSONResponse($this->library->grouped($this->library->photosWithLabel($this->userId, $kind, $value)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/tags')]
	public function tags(): JSONResponse {
		return new JSONResponse($this->library->tags($this->userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/tags/photos')]
	public function photosWithTag(string $path): JSONResponse {
		return new JSONResponse($this->library->grouped($this->library->photosWithTag($this->userId, $path)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/photos/{fileId}', requirements: ['fileId' => '\d+'])]
	public function photo(int $fileId): JSONResponse {
		$photo = $this->library->photo($this->userId, $fileId);
		return $photo === null ? new JSONResponse([], Http::STATUS_NOT_FOUND) : new JSONResponse($photo);
	}

	/** The small picture inside the photo, no content if there is none. Pages show it as an image, so without a token. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/photos/{fileId}/thumbnail', requirements: ['fileId' => '\d+'])]
	public function thumbnail(int $fileId, bool $large = false): Response {
		$file = $this->library->file($this->userId, $fileId);
		if ($file === null || !$file->isReadable()) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		// The same rule as for Nextcloud's previews
		$storage = $file->getStorage();
		if ($storage->instanceOfStorage(ISharedStorage::class)) {
			/** @var ISharedStorage $storage */
			if (!$storage->getShare()->canSeeContent()) {
				return new JSONResponse([], Http::STATUS_FORBIDDEN);
			}
		}
		$jpeg = $this->thumbnails->jpeg($file, $large);
		$response = $jpeg === null
			? new Response(Http::STATUS_NO_CONTENT)
			: new DataDisplayResponse($jpeg, Http::STATUS_OK, ['Content-Type' => 'image/jpeg']);
		$response->cacheFor(3600 * 24, false, true);
		return $response;
	}

	private function error(string $message, int $status = Http::STATUS_BAD_REQUEST): JSONResponse {
		return new JSONResponse(['message' => $message], $status);
	}
}
