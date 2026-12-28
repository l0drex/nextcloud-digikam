<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

use OCA\DigikamSync\AppInfo\Application;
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

	public function writeBack(string $userId): bool {
		return $this->config->getValueBool($userId, Application::APP_ID, 'write_back');
	}

	public function labels(string $userId): bool {
		return $this->config->getValueBool($userId, Application::APP_ID, 'labels', true);
	}

	public function save(string $userId, string $folder, bool $writeBack, bool $labels): void {
		$this->config->setValueString($userId, Application::APP_ID, 'folder', $folder);
		$this->config->setValueBool($userId, Application::APP_ID, 'write_back', $writeBack);
		$this->config->setValueBool($userId, Application::APP_ID, 'labels', $labels);
	}

	/** @return list<string> users that have chosen a folder */
	public function users(): array {
		$folders = $this->config->getValuesByUsers(Application::APP_ID, 'folder');
		return array_map('strval', array_keys(array_filter($folders, static fn ($folder): bool => (string)$folder !== '')));
	}
}
