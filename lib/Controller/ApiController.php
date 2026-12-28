<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Controller;

use OCA\ProPhoto\AppInfo\Application;
use OCA\ProPhoto\BackgroundJob\CrawlUserJob;
use OCA\ProPhoto\Service\LibraryService;
use OCA\ProPhoto\Service\Favorites;
use OCA\ProPhoto\Service\PhotosBridge;
use OCA\ProPhoto\Service\Settings;
use OCA\ProPhoto\Service\Store;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IRequest;

class ApiController extends Controller {
	public function __construct(
		IRequest $request,
		private string $userId,
		private Settings $settings,
		private Store $store,
		private LibraryService $library,
		private PhotosBridge $photos,
		private Favorites $favorites,
		private IRootFolder $root,
		private IJobList $jobs,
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
			'photosAppProblem' => $this->photos->problem(),
			'status' => $this->store->status($this->userId),
		]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/settings')]
	public function saveSettings(string $folder, bool $photosApp = false, bool $favorites = false): JSONResponse {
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
		$this->settings->save($this->userId, $folder, $photosApp, $favorites);
		$this->photos->markOutdated();
		$this->favorites->markOutdated();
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
		return new JSONResponse($this->library->photosOfPerson($this->userId, $name));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/labels')]
	public function labels(): JSONResponse {
		return new JSONResponse(array_map(static fn (array $counts): object => (object)$counts, $this->library->labels($this->userId)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/labels/{kind}/{value}', requirements: ['value' => '\d+'])]
	public function photosWithLabel(string $kind, int $value): JSONResponse {
		return new JSONResponse($this->library->photosWithLabel($this->userId, $kind, $value));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/tags')]
	public function tags(): JSONResponse {
		return new JSONResponse($this->library->tags($this->userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/tags/photos')]
	public function photosWithTag(string $path): JSONResponse {
		return new JSONResponse($this->library->photosWithTag($this->userId, $path));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/photos/{fileId}', requirements: ['fileId' => '\d+'])]
	public function photo(int $fileId): JSONResponse {
		$photo = $this->library->photo($this->userId, $fileId);
		return $photo === null ? new JSONResponse([], Http::STATUS_NOT_FOUND) : new JSONResponse($photo);
	}

	private function error(string $message, int $status = Http::STATUS_BAD_REQUEST): JSONResponse {
		return new JSONResponse(['message' => $message], $status);
	}
}
