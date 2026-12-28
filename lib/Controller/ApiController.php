<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Controller;

use OCA\FileMetadata\AppInfo\Application;
use OCA\FileMetadata\BackgroundJob\CrawlUserJob;
use OCA\FileMetadata\Service\LibraryService;
use OCA\FileMetadata\Service\Favorites;
use OCA\FileMetadata\Service\PhotosBridge;
use OCA\FileMetadata\Service\Settings;
use OCA\FileMetadata\Service\Store;
use OCA\FileMetadata\Service\SyncService;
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
		private SyncService $sync,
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
			$this->sync->forgetUser($this->userId);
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
	#[FrontpageRoute(verb: 'GET', url: '/api/people')]
	public function people(): JSONResponse {
		return new JSONResponse($this->library->people($this->userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/people/files')]
	public function filesOfPerson(string $name): JSONResponse {
		return $this->files($this->library->filesOfPerson($this->userId, $name));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/labels')]
	public function labels(): JSONResponse {
		return new JSONResponse(array_map(static fn (array $counts): object => (object)$counts, $this->library->labels($this->userId)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/labels/{kind}/{value}', requirements: ['value' => '\d+'])]
	public function filesWithLabel(string $kind, int $value): JSONResponse {
		return $this->files($this->library->filesWithLabel($this->userId, $kind, $value));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/tags')]
	public function tags(): JSONResponse {
		return new JSONResponse($this->library->tags($this->userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/tags/files')]
	public function filesWithTag(string $path): JSONResponse {
		return $this->files($this->library->filesWithTag($this->userId, $path));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/files')]
	public function allFiles(): JSONResponse {
		return $this->files($this->library->files($this->userId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/files/{fileId}', requirements: ['fileId' => '\d+'])]
	public function file(int $fileId): JSONResponse {
		$file = $this->library->details($this->userId, $fileId);
		return $file === null ? new JSONResponse([], Http::STATUS_NOT_FOUND) : new JSONResponse($file);
	}

	/** @param list<int> $fileIds */
	private function files(array $fileIds): JSONResponse {
		return new JSONResponse($this->library->describe($this->userId, $fileIds));
	}

	private function error(string $message, int $status = Http::STATUS_BAD_REQUEST): JSONResponse {
		return new JSONResponse(['message' => $message], $status);
	}
}
