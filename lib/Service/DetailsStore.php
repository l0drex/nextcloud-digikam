<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

use OCA\FileMetadata\Metadata\Metadata;
use OCP\Files\File;
use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\FilesMetadata\Model\IFilesMetadata;

/**
 * General fields such as title and creator. They are kept in Nextcloud's own
 * metadata storage, where WebDAV clients find them as nc:metadata-filemetadata-*.
 */
class DetailsStore {
	private const PREFIX = 'filemetadata-';

	public function __construct(
		private IFilesMetadataManager $manager,
	) {
	}

	/** @param array<string, string|list<string>> $details */
	public function save(File $file, array $details): void {
		$metadata = $this->manager->getMetadataForNode($file, true);
		foreach (Metadata::DETAILS as $key => $isList) {
			if (!isset($details[$key])) {
				$metadata->unset(self::PREFIX . $key);
			} elseif ($isList) {
				$metadata->setStringList(self::PREFIX . $key, $details[$key]);
			} else {
				$metadata->setString(self::PREFIX . $key, $details[$key]);
			}
		}
		$this->manager->saveMetadata($metadata);
	}

	public function forget(int $fileId): void {
		try {
			$metadata = $this->manager->getMetadata($fileId);
		} catch (FilesMetadataNotFoundException) {
			return;
		}
		$this->manager->saveMetadata($metadata->removeStartsWith(self::PREFIX));
	}

	/** @return array<string, string|list<string>> also what the Photos app found out about a photo */
	public function get(File $file): array {
		try {
			$metadata = $this->manager->getMetadataForNode($file);
		} catch (FilesMetadataNotFoundException) {
			return [];
		}
		$result = [];
		foreach (Metadata::DETAILS as $key => $isList) {
			if ($metadata->hasKey(self::PREFIX . $key)) {
				$result[$key] = $isList ? $metadata->getStringList(self::PREFIX . $key) : $metadata->getString(self::PREFIX . $key);
			}
		}
		return Metadata::cleanDetails($result + $this->fromPhotos($metadata));
	}

	/** @return array<string, string> */
	private function fromPhotos(IFilesMetadata $metadata): array {
		$array = static fn (string $key): array => $metadata->hasKey($key) ? $metadata->getArray($key) : [];
		$text = static fn (mixed $value): string => is_string($value) && !str_starts_with($value, 'base64:') ? trim($value) : '';
		$exif = $array('photos-exif');
		$ifd0 = $array('photos-ifd0');
		$size = $array('photos-size');
		$make = $text($ifd0['Make'] ?? null);
		$model = $text($ifd0['Model'] ?? null);
		$taken = $text($exif['DateTimeOriginal'] ?? null);
		return [
			// EXIF separates the parts of a date by colons
			'created' => preg_match('/^(\d{4}):(\d\d):(\d\d) (\d\d:\d\d:\d\d)/', $taken, $m) ? "$m[1]-$m[2]-$m[3]T$m[4]" : '',
			// Many models already start with the name of the maker
			'camera' => $make !== '' && stripos($model, $make) !== 0 ? trim("$make $model") : $model,
			'dimensions' => isset($size['width'], $size['height']) ? $size['width'] . ' × ' . $size['height'] : '',
		];
	}
}
