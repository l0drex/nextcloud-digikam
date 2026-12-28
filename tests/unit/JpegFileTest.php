<?php

declare(strict_types=1);

use OCA\FileMetadata\Metadata\JpegFile;
use OCA\FileMetadata\Metadata\PhotoMetadata;
use OCA\FileMetadata\Metadata\UnsupportedException;
use PHPUnit\Framework\TestCase;

final class JpegFileTest extends TestCase {
	private const SCAN = "\xFF\xDA\x00\x04\x01\x02image data \xFF\x00 with \xFF\xE1 markers\xFF\xD9trailing video";

	private static function xmp(): string {
		return file_get_contents(__DIR__ . '/../data/digikam.xmp');
	}

	/** @param list<array{0: int, 1: string}> $segments */
	private static function jpeg(array $segments): string {
		$out = "\xFF\xD8";
		foreach ($segments as [$marker, $data]) {
			$out .= "\xFF" . chr($marker) . pack('n', strlen($data) + 2) . $data;
		}
		return $out . self::SCAN;
	}

	private static function xmpSegment(string $xmp): array {
		return [0xE1, "http://ns.adobe.com/xap/1.0/\0" . $xmp];
	}

	private static function stream(string $data) {
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, $data);
		rewind($stream);
		return $stream;
	}

	private static function read(string $jpeg): PhotoMetadata {
		return JpegFile::parse(self::stream($jpeg))->read();
	}

	public function testRead(): void {
		$metadata = self::read(self::jpeg([self::xmpSegment(self::xmp())]));
		self::assertSame(['People/Alice', 'People/Bob', 'Places/Köln'], $metadata->tags);
		self::assertSame(['rating' => 4, 'color' => 2, 'pick' => 3], $metadata->labels);
		self::assertSame(['Alice', 'Bob'], array_map(static fn ($f) => $f->name, $metadata->faces));
		self::assertSame(0.25, $metadata->faces[0]->x);
	}

	public function testNoMetadata(): void {
		self::assertEquals(new PhotoMetadata(), self::read(self::jpeg([])));
	}

	public function testOrientation(): void {
		$exif = [0xE1, "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0"];
		self::assertSame(6, self::read(self::jpeg([$exif, [0xDB, 'tables']]))->orientation);
	}

	public function testOtherTagLists(): void {
		// Files from other programs may only have one of the lists that digiKam reads
		$xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:lr="http://ns.adobe.com/lightroom/1.0/"><lr:hierarchicalSubject><rdf:Bag>'
			. '<rdf:li>Places|Köln</rdf:li></rdf:Bag></lr:hierarchicalSubject></rdf:Description></rdf:RDF></x:xmpmeta>';
		self::assertSame(['Places/Köln'], self::read(self::jpeg([self::xmpSegment($xmp)]))->tags);
	}

	public function testMicrosoftFaces(): void {
		$xmp = str_replace('mwg-rs:Regions', 'mwg-rs:Other', self::xmp());
		$faces = self::read(self::jpeg([self::xmpSegment($xmp)]))->faces;
		self::assertSame(['Alice', 'Bob'], array_map(static fn ($f) => $f->name, $faces));
		self::assertEqualsWithDelta(0.25, $faces[0]->x, 0.0001);
	}

	public function testDamagedFiles(): void {
		foreach (['', 'GIF89a', "\xFF\xD8\xFF\xE1\xFF\xFFshort", self::jpeg([self::xmpSegment('<x:xmpmeta')]),
			self::jpeg([self::xmpSegment('<!DOCTYPE a [<!ENTITY b "c">]>' . self::xmp())])] as $data) {
			try {
				self::read($data);
				self::fail('Accepted a damaged file');
			} catch (UnsupportedException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
