<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Service;

use OCA\FileMetadata\Metadata\JpegFile;
use OCA\FileMetadata\Metadata\Metadata;
use OCA\FileMetadata\Metadata\OfficeFile;
use OCA\FileMetadata\Metadata\XmpDocument;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\ITempManager;

/**
 * Reads the metadata of files in Nextcloud. Any file can have a sidecar. Without
 * one, it depends on the format whether there is something to read in the file.
 */
class MetadataReader {
	/** First parts of the MIME types, to search for all files. Folders are httpd/unix-directory. */
	public const TYPES = ['application', 'audio', 'chemical', 'font', 'image', 'message', 'model', 'text', 'video'];

	private const SCAN_BYTES = 1048576;
	private const MAX_SIDECAR = 16777216;
	private const MAX_OFFICE = 104857600;
	/** Formats that can hold an XMP packet as plain text */
	private const WITH_PACKET = '#^(image/|video/|audio/|application/(pdf|postscript|illustrator|x-photoshop)$)#';

	public function __construct(
		private ITempManager $temp,
	) {
	}

	/** Sidecars belong to another file */
	public static function isSupported(File $file): bool {
		return !self::isSidecar($file);
	}

	public static function isSidecar(File $file): bool {
		return str_ends_with(strtolower($file->getName()), '.xmp');
	}

	public function read(File $file): Metadata {
		$mimeType = $file->getMimeType();
		if ($mimeType === 'image/jpeg') {
			$stream = $this->open($file);
			try {
				return JpegFile::parse($stream)->read();
			} finally {
				fclose($stream);
			}
		}
		$sidecar = $this->sidecar($file);
		if ($sidecar !== null) {
			return (new XmpDocument($sidecar))->read();
		}
		if ($file->getSize() === 0) {
			return new Metadata();
		}
		if (OfficeFile::isSupported($mimeType)) {
			return $file->getSize() <= self::MAX_OFFICE ? $this->office($file) : new Metadata();
		}
		$packet = preg_match(self::WITH_PACKET, $mimeType) ? $this->embeddedPacket($file) : null;
		return $packet === null ? new Metadata() : (new XmpDocument($packet))->read();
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

	/** ZIP archives can only be opened from a local path */
	private function office(File $file): Metadata {
		$path = $this->temp->getTemporaryFile();
		if ($path === false) {
			throw new \RuntimeException('Could not create a temporary file');
		}
		$stream = $this->open($file);
		try {
			if (file_put_contents($path, $stream) === false) {
				throw new \RuntimeException('Could not write a temporary file');
			}
			return OfficeFile::read($path);
		} finally {
			fclose($stream);
			unlink($path);
		}
	}

	/** Images usually hold the packet near the start. PDF files can have it anywhere, but often near the end. */
	private function embeddedPacket(File $file): ?string {
		$isPdf = $file->getMimeType() === 'application/pdf';
		$stream = $this->open($file);
		try {
			$data = (string)stream_get_contents($stream, self::SCAN_BYTES);
			if ($isPdf && $file->getSize() > strlen($data)) {
				$rest = min(self::SCAN_BYTES, $file->getSize() - strlen($data));
				if (fseek($stream, -$rest, SEEK_END) === 0) {
					$tail = (string)stream_get_contents($stream);
					$data = self::findPacket($tail, true) !== null ? $tail : $data;
				}
			}
		} finally {
			fclose($stream);
		}
		return self::findPacket($data, $isPdf);
	}

	/** @param bool $last changes are appended to PDF files, so the last packet counts there */
	public static function findPacket(string $data, bool $last): ?string {
		$start = $last ? strrpos($data, '<x:xmpmeta') : strpos($data, '<x:xmpmeta');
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
