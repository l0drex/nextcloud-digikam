<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Metadata;

/** Reads the metadata of a JPEG file. Only its header is loaded. */
final class JpegFile {
	private const XMP = "http://ns.adobe.com/xap/1.0/\0";

	/** @param list<array{marker: int, data: string}> $segments everything before the image data */
	private function __construct(
		private readonly array $segments,
	) {
	}

	/** @param resource $stream positioned at the start of the file */
	public static function parse($stream): self {
		if (self::readExact($stream, 2) !== "\xFF\xD8") {
			throw new UnsupportedException('Not a JPEG file');
		}
		$segments = [];
		while (true) {
			if (self::readExact($stream, 1) !== "\xFF") {
				throw new UnsupportedException('JPEG structure is damaged');
			}
			do {
				$marker = ord(self::readExact($stream, 1));
			} while ($marker === 0xFF);
			if ($marker === 0xDA) {
				return new self($segments);
			}
			if ($marker < 0xC0 || ($marker >= 0xD0 && $marker <= 0xD9)) {
				throw new UnsupportedException('JPEG structure is damaged');
			}
			$length = unpack('n', self::readExact($stream, 2))[1];
			if ($length < 2) {
				throw new UnsupportedException('JPEG structure is damaged');
			}
			$segments[] = ['marker' => $marker, 'data' => self::readExact($stream, $length - 2)];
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
		$packet = null;
		foreach ($this->segments as $segment) {
			if ($segment['marker'] === 0xE1 && str_starts_with($segment['data'], self::XMP)) {
				$packet = substr($segment['data'], strlen(self::XMP));
				break;
			}
		}
		$exif = $this->exif();
		return (new XmpDocument($packet))->read($exif?->orientation() ?? 1, $exif?->taken());
	}

	private function exif(): ?Exif {
		foreach ($this->segments as $segment) {
			if ($segment['marker'] === 0xE1 && str_starts_with($segment['data'], "Exif\0\0")) {
				return new Exif(substr($segment['data'], 6));
			}
		}
		return null;
	}
}
