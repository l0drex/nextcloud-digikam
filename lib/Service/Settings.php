<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

use OCA\FileMetadata\AppInfo\Application;
use OCP\Config\IUserConfig;

class Settings {
	public function __construct(
		private IUserConfig $config,
	) {
	}

	/** Path inside the user's files, '' while sync is off */
	public function folder(string $userId): string {
		return $this->config->getValueString($userId, Application::APP_ID, 'folder');
	}

	/** Show the people of this user's folder in the Photos app, for everyone who can access it */
	public function photosApp(string $userId): bool {
		return $this->config->getValueBool($userId, Application::APP_ID, 'photos_app');
	}

	/** @return list<string> */
	public function usersWithPhotosApp(): array {
		return array_values(array_filter($this->users(), $this->photosApp(...)));
	}

	/** Make photos with five stars favorites of this user */
	public function favorites(string $userId): bool {
		return $this->config->getValueBool($userId, Application::APP_ID, 'favorites');
	}

	/** @return list<string> */
	public function usersWithFavorites(): array {
		return array_map('strval', iterator_to_array($this->config->searchUsersByValueBool(Application::APP_ID, 'favorites', true), false));
	}

	public function save(string $userId, string $folder, bool $photosApp, bool $favorites): void {
		$this->config->setValueString($userId, Application::APP_ID, 'folder', $folder);
		$this->config->setValueBool($userId, Application::APP_ID, 'photos_app', $photosApp);
		$this->config->setValueBool($userId, Application::APP_ID, 'favorites', $favorites);
	}

	/** @return list<string> users that have chosen a folder */
	public function users(): array {
		$folders = $this->config->getValuesByUsers(Application::APP_ID, 'folder');
		return array_map('strval', array_keys(array_filter($folders, static fn ($folder): bool => (string)$folder !== '')));
	}
}
