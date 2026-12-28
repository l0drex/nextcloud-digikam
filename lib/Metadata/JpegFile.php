<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Metadata;

/**
 * Reads and replaces the metadata of a JPEG file. Only the XMP packet and, when
 * tags are removed, matching IPTC keywords change. All other bytes, the image
 * data among them, are copied as they are.
 */
final class JpegFile {
	private const XMP = "http://ns.adobe.com/xap/1.0/\0";
	private const XMP_EXTENSION = "http://ns.adobe.com/xmp/extension/\0";
	private const MAX_PAYLOAD = 65533;
	private const PADDING = 2048;

	/**
	 * @param list<array{marker: int, data: string}> $segments everything before the image data
	 * @param int $scanOffset where the image data starts
	 */
	private function __construct(
		private array $segments,
		private readonly int $scanOffset,
	) {
	}

	/** @param resource $stream positioned at the start of the file */
	public static function parse($stream): self {
		$offset = 2;
		if (self::readExact($stream, 2) !== "\xFF\xD8") {
			throw new UnsupportedException('Not a JPEG file');
		}
		$segments = [];
		while (true) {
			$start = $offset;
			if (self::readExact($stream, 1) !== "\xFF") {
				throw new UnsupportedException('JPEG structure is damaged');
			}
			$offset++;
			do {
				$marker = ord(self::readExact($stream, 1));
				$offset++;
			} while ($marker === 0xFF);
			if ($marker === 0xDA) {
				return new self($segments, $start);
			}
			if ($marker < 0xC0 || ($marker >= 0xD0 && $marker <= 0xD9)) {
				throw new UnsupportedException('JPEG structure is damaged');
			}
			$length = unpack('n', self::readExact($stream, 2))[1];
			if ($length < 2) {
				throw new UnsupportedException('JPEG structure is damaged');
			}
			$segments[] = ['marker' => $marker, 'data' => self::readExact($stream, $length - 2)];
			$offset += $length;
		}
	}

	/** @param resource $stream */
	private static function readExact($stream, int $length): string {
		$data = '';
		while (strlen($data) < $length) {
			$chunk = fread($stream, $length - strlen($data));
			if ($chunk === false || $chunk === '') {
				throw new UnsupportedException('JPEG file ends too early');
			}
			$data .= $chunk;
		}
		return $data;
	}

	public function read(): PhotoMetadata {
		$index = $this->xmpIndex();
		return $this->xmp($index)->read($this->orientation());
	}

	/**
	 * @param resource $source the complete original file, seekable
	 * @param resource $target receives the changed file
	 */
	public function write(MetadataChange $change, $source, $target): void {
		$segments = $this->segments;
		foreach ($segments as $segment) {
			if ($segment['marker'] === 0xE1 && str_starts_with($segment['data'], self::XMP_EXTENSION)
				&& preg_match('/TagsList|hierarchicalSubject|RegionList|RegionInfo/', $segment['data'])) {
				throw new UnsupportedException('Tags are stored in extended XMP');
			}
		}

		$index = $this->xmpIndex();
		$xmp = $this->xmp($index);
		$xmp->apply($change);
		$data = self::XMP . $xmp->toPacket();
		$oldLength = $index === null ? 0 : strlen($segments[$index]['data']);
		// Keep the size if possible, so nothing after the packet has to move
		$length = strlen($data) <= $oldLength ? $oldLength : min(strlen($data) + self::PADDING, self::MAX_PAYLOAD);
		if (strlen($data) > self::MAX_PAYLOAD) {
			throw new UnsupportedException('Metadata does not fit into the JPEG file');
		}
		$trailer = '<?xpacket end="w"?>';
		$data = substr($data, 0, -strlen($trailer)) . str_repeat(' ', $length - strlen($data)) . $trailer;

		if ($index === null) {
			// After JFIF and EXIF, before everything else
			$index = 0;
			while (isset($segments[$index]) && ($segments[$index]['marker'] === 0xE0
				|| ($segments[$index]['marker'] === 0xE1 && str_starts_with($segments[$index]['data'], "Exif\0")))) {
				$index++;
			}
			array_splice($segments, $index, 0, [['marker' => 0xE1, 'data' => $data]]);
		} else {
			$segments[$index]['data'] = $data;
		}

		$keywords = $this->removedKeywords($change);
		foreach ($segments as $i => $segment) {
			if ($keywords !== [] && $segment['marker'] === 0xED) {
				$segments[$i]['data'] = Iptc::removeKeywords($segment['data'], $keywords);
			}
		}

		// Multi-picture files address their other images relative to the MPF
		// segment, so nothing behind it may move
		if (self::sizeAfterMpf($segments) !== self::sizeAfterMpf($this->segments)) {
			throw new UnsupportedException('Changing the metadata would break the images embedded in this file');
		}

		fwrite($target, "\xFF\xD8");
		foreach ($segments as $segment) {
			fwrite($target, "\xFF" . chr($segment['marker']) . pack('n', strlen($segment['data']) + 2) . $segment['data']);
		}
		fseek($source, $this->scanOffset);
		if (stream_copy_to_stream($source, $target) === false) {
			throw new \RuntimeException('Could not copy the image data');
		}
	}

	/**
	 * Hash of everything a metadata change must not touch.
	 *
	 * @param resource $stream
	 */
	public function contentHash($stream): string {
		$hash = hash_init('sha256');
		foreach ($this->segments as $segment) {
			if ($segment['marker'] === 0xED || ($segment['marker'] === 0xE1 && str_starts_with($segment['data'], self::XMP))) {
				continue;
			}
			hash_update($hash, chr($segment['marker']) . $segment['data']);
		}
		fseek($stream, $this->scanOffset);
		hash_update_stream($hash, $stream);
		return hash_final($hash);
	}

	private function xmpIndex(): ?int {
		foreach ($this->segments as $i => $segment) {
			if ($segment['marker'] === 0xE1 && str_starts_with($segment['data'], self::XMP)) {
				return $i;
			}
		}
		return null;
	}

	private function xmp(?int $index): XmpDocument {
		return new XmpDocument($index === null ? null : substr($this->segments[$index]['data'], strlen(self::XMP)));
	}

	/** @param list<array{marker: int, data: string}> $segments */
	private static function sizeAfterMpf(array $segments): ?int {
		$size = null;
		foreach ($segments as $segment) {
			if ($size !== null) {
				$size += strlen($segment['data']) + 4;
			} elseif ($segment['marker'] === 0xE2 && str_starts_with($segment['data'], "MPF\0")) {
				$size = 0;
			}
		}
		return $size;
	}

	/** @return list<string> */
	private function removedKeywords(MetadataChange $change): array {
		$kept = array_map(static fn (string $p): string => mb_strtolower(XmpDocument::leaf($p)), $change->add);
		$removed = [];
		foreach ($change->remove as $path) {
			if (Labels::fromPath($path) === null && !in_array(mb_strtolower(XmpDocument::leaf($path)), $kept, true)) {
				array_push($removed, $path, XmpDocument::leaf($path));
			}
		}
		return $removed;
	}

	private function orientation(): int {
		foreach ($this->segments as $segment) {
			if ($segment['marker'] !== 0xE1 || !str_starts_with($segment['data'], "Exif\0\0")) {
				continue;
			}
			$tiff = substr($segment['data'], 6);
			$little = str_starts_with($tiff, 'II');
			$short = static fn (int $at): int => strlen($tiff) >= $at + 2 ? unpack($little ? 'v' : 'n', $tiff, $at)[1] : 0;
			$long = static fn (int $at): int => strlen($tiff) >= $at + 4 ? unpack($little ? 'V' : 'N', $tiff, $at)[1] : 0;
			$ifd = $long(4);
			for ($i = 0, $count = $short($ifd); $i < $count; $i++) {
				$entry = $ifd + 2 + 12 * $i;
				if ($short($entry) === 0x0112) {
					$value = $short($entry + 8);
					return $value >= 1 && $value <= 8 ? $value : 1;
				}
			}
			return 1;
		}
		return 1;
	}
}
