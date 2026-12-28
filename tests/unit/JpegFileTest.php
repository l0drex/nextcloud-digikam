<?php

declare(strict_types=1);

use OCA\DigikamSync\Metadata\JpegFile;
use OCA\DigikamSync\Metadata\MetadataChange;
use OCA\DigikamSync\Metadata\PhotoMetadata;
use OCA\DigikamSync\Metadata\UnsupportedException;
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

	private static function change(string $jpeg, MetadataChange $change): string {
		$source = self::stream($jpeg);
		$target = self::stream('');
		$file = JpegFile::parse($source);
		$file->write($change, $source, $target);
		rewind($target);
		self::assertSame($file->contentHash($source), JpegFile::parse($target)->contentHash($target));
		rewind($target);
		$result = stream_get_contents($target);
		self::assertStringEndsWith(self::SCAN, $result);
		return $result;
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

	public function testChangeTagsAndLabels(): void {
		$result = self::change(self::jpeg([self::xmpSegment(self::xmp())]), new MetadataChange(
			['Places/Übersee & <Co>', 'digiKam/Rating/5'],
			['Places/Köln', 'digiKam/Color/Orange'],
		));
		$metadata = self::read($result);
		self::assertSame(['People/Alice', 'People/Bob', 'Places/Übersee & <Co>'], $metadata->tags);
		self::assertSame(['rating' => 5, 'pick' => 3], $metadata->labels);
		self::assertStringNotContainsString('Köln', $result);
		// Unrelated properties survive
		self::assertStringContainsString('keyword of another program', $result);
		self::assertStringContainsString('A caption', $result);
		self::assertStringContainsString('_Digikam_Internal_Tags_/Scanned', $result);
	}

	public function testRenameAndRemoveFaces(): void {
		$jpeg = self::jpeg([self::xmpSegment(self::xmp())]);
		[$alice, $bob] = self::read($jpeg)->faces;
		$result = self::change($jpeg, new MetadataChange(faces: [[$alice, 'Carol & Co'], [$bob, '']]));
		$faces = self::read($result)->faces;
		self::assertCount(1, $faces);
		self::assertSame('Carol & Co', $faces[0]->name);
		self::assertTrue($faces[0]->sameRegion($alice));
		// Both region formats have to agree
		self::assertStringNotContainsString('PersonDisplayName="Bob"', $result);
		self::assertStringContainsString('Carol &amp; Co', $result);
		self::assertStringNotContainsString('PersonDisplayName="Alice"', $result);
	}

	public function testAddToFileWithoutXmp(): void {
		$exif = [0xE1, "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0"];
		$result = self::change(self::jpeg([$exif, [0xDB, 'tables']]), new MetadataChange(['A/B', 'digiKam/Pick/Accepted']));
		$metadata = self::read($result);
		self::assertSame(['A/B'], $metadata->tags);
		self::assertSame(['pick' => 3], $metadata->labels);
		self::assertSame(6, $metadata->orientation);
	}

	public function testRemovingLastTagLeavesNoFallback(): void {
		$record = static fn (string $k): string => "\x1C\x02\x19" . pack('n', strlen($k)) . $k;
		$iptc = $record('Köln') . $record('other');
		$app13 = [0xED, "Photoshop 3.0\0" . "8BIM\x04\x04\0\0" . pack('N', strlen($iptc)) . $iptc . (strlen($iptc) % 2 ? "\0" : '')];
		$xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:lr="http://ns.adobe.com/lightroom/1.0/"><lr:hierarchicalSubject><rdf:Bag>'
			. '<rdf:li>Places|Köln</rdf:li></rdf:Bag></lr:hierarchicalSubject></rdf:Description></rdf:RDF></x:xmpmeta>';
		$jpeg = self::jpeg([self::xmpSegment($xmp), $app13]);
		self::assertSame(['Places/Köln'], self::read($jpeg)->tags);
		$result = self::change($jpeg, new MetadataChange([], ['Places/Köln']));
		self::assertSame([], self::read($result)->tags);
		self::assertStringNotContainsString('Köln', $result);
		self::assertStringContainsString($record('other'), $result);
	}

	public function testRefusesToMoveEmbeddedImages(): void {
		$jpeg = self::jpeg([[0xE2, "MPF\0index"], self::xmpSegment(self::xmp())]);
		$this->expectException(UnsupportedException::class);
		self::change($jpeg, new MetadataChange([str_repeat('long', 50)]));
	}

	public function testPaddingIsReused(): void {
		$first = self::change(self::jpeg([self::xmpSegment(self::xmp())]), new MetadataChange(['x']));
		$second = self::change($first, new MetadataChange(['y']));
		self::assertSame(strlen($first), strlen($second));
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
