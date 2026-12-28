<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

use OCA\FileMetadata\Metadata\JpegFile;
use OCA\FileMetadata\Metadata\PhotoMetadata;
use OCA\FileMetadata\Metadata\XmpDocument;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;

/** Reads digiKam metadata of files in Nextcloud. */
class PhotoFile {
	private const SCAN_BYTES = 1048576;
	private const MAX_SIDECAR = 16777216;

	public static function isSupported(string $mimeType): bool {
		return str_starts_with($mimeType, 'image/') || str_starts_with($mimeType, 'video/');
	}

	public function read(File $file): PhotoMetadata {
		if ($file->getMimeType() === 'image/jpeg') {
			$stream = $this->open($file);
			try {
				return JpegFile::parse($stream)->read();
			} finally {
				fclose($stream);
			}
		}
		$packet = $this->sidecar($file) ?? $this->embeddedPacket($file);
		return $packet === null ? new PhotoMetadata() : (new XmpDocument($packet))->read();
	}

	private function sidecar(File $file): ?string {
		$parent = $file->getParent();
		if (!$parent instanceof Folder) {
			return null;
		}
		try {
			$sidecar = $parent->get($file->getName() . '.xmp');
		} catch (NotFoundException) {
			return null;
		}
		return $sidecar instanceof File && $sidecar->getSize() <= self::MAX_SIDECAR ? $sidecar->getContent() : null;
	}

	/** RAW, PNG, WebP and others usually hold the packet as plain text near the start */
	private function embeddedPacket(File $file): ?string {
		$stream = $this->open($file);
		try {
			$data = (string)stream_get_contents($stream, self::SCAN_BYTES);
		} finally {
			fclose($stream);
		}
		$start = strpos($data, '<x:xmpmeta');
		$end = $start === false ? false : strpos($data, '</x:xmpmeta>', $start);
		return $end === false ? null : substr($data, $start, $end + strlen('</x:xmpmeta>') - $start);
	}

	/**
	 * For reading metadata. Goes past Nextcloud's file locks, which would cost
	 * more than the reading itself. If the file is being replaced right now, it
	 * is queued again once that is done.
	 *
	 * @return resource
	 */
	private function open(File $file) {
		$stream = $file->getStorage()->fopen($file->getInternalPath(), 'r');
		if (!is_resource($stream)) {
			throw new \RuntimeException('Could not open the file');
		}
		return $stream;
	}
}
