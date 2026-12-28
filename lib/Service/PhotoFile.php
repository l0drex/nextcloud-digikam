<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Service;

use OCA\DigikamSync\Metadata\JpegFile;
use OCA\DigikamSync\Metadata\MetadataChange;
use OCA\DigikamSync\Metadata\PhotoMetadata;
use OCA\DigikamSync\Metadata\UnsupportedException;
use OCA\DigikamSync\Metadata\XmpDocument;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\ITempManager;

/** Reads and writes digiKam metadata of files in Nextcloud. */
class PhotoFile {
	private const SCAN_BYTES = 1048576;
	private const MAX_SIDECAR = 16777216;

	public function __construct(
		private ITempManager $temp,
	) {
	}

	public static function isSupported(string $mimeType): bool {
		return str_starts_with($mimeType, 'image/') || str_starts_with($mimeType, 'video/');
	}

	public function canWrite(File $file): bool {
		return $file->getMimeType() === 'image/jpeg' && $file->isUpdateable();
	}

	public function read(File $file): PhotoMetadata {
		if ($file->getMimeType() === 'image/jpeg') {
			$stream = $this->openUnlocked($file);
			try {
				return JpegFile::parse($stream)->read();
			} finally {
				fclose($stream);
			}
		}
		$packet = $this->sidecar($file) ?? $this->embeddedPacket($file);
		return $packet === null ? new PhotoMetadata() : (new XmpDocument($packet))->read();
	}

	/**
	 * Works on a copy, checks it, and only then replaces the photo.
	 *
	 * @return PhotoMetadata the metadata now in the file
	 */
	public function write(File $file, MetadataChange $change): PhotoMetadata {
		if (!$this->canWrite($file)) {
			throw new UnsupportedException('This file cannot be changed');
		}
		$etag = $file->getEtag();
		$original = $this->tempStream();
		$changed = $this->tempStream();
		try {
			$stream = $this->open($file);
			$copied = stream_copy_to_stream($stream, $original);
			fclose($stream);
			if ($copied === false || $copied !== (int)$file->getSize()) {
				throw new \RuntimeException('Could not read the whole photo');
			}

			rewind($original);
			$before = JpegFile::parse($original);
			$before->write($change, $original, $changed);

			rewind($changed);
			$after = JpegFile::parse($changed);
			if ($after->contentHash($changed) !== $before->contentHash($original)) {
				throw new \RuntimeException('Refusing to write: the image data would change');
			}
			$metadata = $after->read();
			$this->verify($change, $metadata);

			$parent = $file->getParent();
			$current = $parent->getFirstNodeById($file->getId());
			if (!$current instanceof File || $current->getEtag() !== $etag) {
				throw new \RuntimeException('The photo was changed in the meantime');
			}

			$expected = $this->hash($changed);
			try {
				rewind($changed);
				$file->putContent($changed);
				$stream = $this->open($file);
				$actual = $this->hash($stream, false);
				fclose($stream);
				if ($actual !== $expected) {
					throw new \RuntimeException('The photo was not written completely');
				}
			} catch (\OCP\Lock\LockedException|\OCP\Files\NotPermittedException $e) {
				// Nothing was written
				throw $e;
			} catch (\Throwable $e) {
				if (!is_resource($original)) {
					throw $e;
				}
				rewind($original);
				$file->putContent($original);
				throw $e;
			}
			return $metadata;
		} finally {
			foreach ([$original, $changed] as $stream) {
				// putContent may have closed it
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
			$this->temp->clean();
		}
	}

	private function verify(MetadataChange $change, PhotoMetadata $metadata): void {
		$paths = array_map('mb_strtolower', $metadata->tags);
		foreach ($change->add as $path) {
			if (!in_array(mb_strtolower($path), $paths, true)) {
				throw new \RuntimeException('Refusing to write: a tag would be lost');
			}
		}
		foreach ($change->remove as $path) {
			if (in_array(mb_strtolower($path), $paths, true)) {
				throw new \RuntimeException('Refusing to write: a tag could not be removed');
			}
		}
		foreach ($change->labels as $kind => $value) {
			if (($metadata->labels[$kind] ?? 0) !== $value) {
				throw new \RuntimeException('Refusing to write: a label would be lost');
			}
		}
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
		$stream = $this->openUnlocked($file);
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
	private function openUnlocked(File $file) {
		$stream = $file->getStorage()->fopen($file->getInternalPath(), 'r');
		if (!is_resource($stream)) {
			throw new \RuntimeException('Could not open the file');
		}
		return $stream;
	}

	/** @return resource */
	private function open(File $file) {
		$stream = $file->fopen('r');
		if (!is_resource($stream)) {
			throw new \RuntimeException('Could not open the file');
		}
		return $stream;
	}

	/** @return resource */
	private function tempStream() {
		$path = $this->temp->getTemporaryFile();
		$stream = $path === false ? false : fopen($path, 'w+b');
		if ($stream === false) {
			throw new \RuntimeException('Could not create a temporary file');
		}
		return $stream;
	}

	/** @param resource $stream */
	private function hash($stream, bool $rewind = true): string {
		if ($rewind) {
			rewind($stream);
		}
		$hash = hash_init('sha256');
		hash_update_stream($hash, $stream);
		return hash_final($hash);
	}
}
