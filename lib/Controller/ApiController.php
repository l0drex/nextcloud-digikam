<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Controller;

use OCA\DigikamSync\AppInfo\Application;
use OCA\DigikamSync\BackgroundJob\CrawlUserJob;
use OCA\DigikamSync\Metadata\Labels;
use OCA\DigikamSync\Service\LibraryService;
use OCA\DigikamSync\Service\Settings;
use OCA\DigikamSync\Service\Store;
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
			'writeBack' => $this->settings->writeBack($this->userId),
			'status' => $this->store->status($this->userId),
		]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/settings')]
	public function saveSettings(string $folder, bool $writeBack): JSONResponse {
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
		$changed = $writeBack !== $this->settings->writeBack($this->userId);
		$this->settings->save($this->userId, $folder, $writeBack);
		if ($folder === '') {
			$this->store->forgetUser($this->userId);
		} else {
			if ($changed) {
				$this->store->resetState($this->userId);
			}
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
	#[FrontpageRoute(verb: 'PUT', url: '/api/photos/{fileId}/labels/{kind}', requirements: ['fileId' => '\d+'])]
	public function changeLabel(int $fileId, string $kind, int $value): JSONResponse {
		if (!Labels::isValid($kind, $value)) {
			return $this->error('This label does not exist');
		}
		return $this->library->changeLabel($this->userId, $fileId, $kind, $value)
			? new JSONResponse($this->library->photo($this->userId, $fileId))
			: $this->error('You cannot change this photo', Http::STATUS_FORBIDDEN);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/photos/{fileId}', requirements: ['fileId' => '\d+'])]
	public function photo(int $fileId): JSONResponse {
		$photo = $this->library->photo($this->userId, $fileId);
		return $photo === null ? new JSONResponse([], Http::STATUS_NOT_FOUND) : new JSONResponse($photo);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/people/rename')]
	public function rename(string $name, string $newName): JSONResponse {
		$newName = trim($newName);
		if (!$this->validName($newName)) {
			return $this->error('This name cannot be used');
		}
		$changed = $this->library->rename($this->userId, $name, $newName);
		return $changed === 0
			? $this->error('You cannot change any of these photos', Http::STATUS_FORBIDDEN)
			: new JSONResponse(['changed' => $changed]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/photos/{fileId}/faces/{faceId}', requirements: ['fileId' => '\d+', 'faceId' => '\d+'])]
	public function changeFace(int $fileId, int $faceId, string $name): JSONResponse {
		$name = trim($name);
		if (!$this->validName($name)) {
			return $this->error('This name cannot be used');
		}
		return $this->applyFace($fileId, $faceId, $name);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/photos/{fileId}/faces/{faceId}', requirements: ['fileId' => '\d+', 'faceId' => '\d+'])]
	public function removeFace(int $fileId, int $faceId): JSONResponse {
		return $this->applyFace($fileId, $faceId, '');
	}

	private function applyFace(int $fileId, int $faceId, string $name): JSONResponse {
		return $this->library->changeFace($this->userId, $fileId, $faceId, $name)
			? new JSONResponse($this->library->photo($this->userId, $fileId))
			: $this->error('You cannot change this photo', Http::STATUS_FORBIDDEN);
	}

	/** "/" and "|" separate the levels of a tag inside the photo */
	private function validName(string $name): bool {
		return $name !== '' && mb_strlen($name) <= 200 && !preg_match('#[/|\x00-\x1F]#u', $name) && mb_check_encoding($name, 'UTF-8');
	}

	private function error(string $message, int $status = Http::STATUS_BAD_REQUEST): JSONResponse {
		return new JSONResponse(['message' => $message], $status);
	}
}
