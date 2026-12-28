<?php

declare(strict_types=1);

use OCA\FileMetadata\Metadata\OfficeFile;
use OCA\FileMetadata\Metadata\Metadata;
use OCA\FileMetadata\Metadata\UnsupportedException;
use PHPUnit\Framework\TestCase;

final class OfficeFileTest extends TestCase {
	private static function read(string $entry, string $xml): Metadata {
		$path = tempnam(sys_get_temp_dir(), 'fmd');
		try {
			$zip = new ZipArchive();
			$zip->open($path, ZipArchive::OVERWRITE);
			$zip->addFromString($entry, $xml);
			$zip->close();
			return OfficeFile::read($path);
		} finally {
			unlink($path);
		}
	}

	public function testOpenDocument(): void {
		$metadata = self::read('meta.xml', '<office:document-meta xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
			. ' xmlns:meta="urn:oasis:names:tc:opendocument:xmlns:meta:1.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><office:meta>'
			. '<dc:title>Report</dc:title><meta:keyword>Work/Reports</meta:keyword><meta:keyword>2024</meta:keyword>'
			. '<meta:initial-creator>Alice</meta:initial-creator><dc:creator>Bob</dc:creator>'
			. '<meta:creation-date>2024-05-01T10:00:00</meta:creation-date></office:meta></office:document-meta>');
		self::assertSame(['Work/Reports', '2024'], $metadata->tags);
		self::assertSame(['title' => 'Report', 'creators' => ['Alice'], 'created' => '2024-05-01T10:00:00'], $metadata->details);
	}

	public function testMicrosoft(): void {
		$metadata = self::read('docProps/core.xml', '<cp:coreProperties'
			. ' xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"'
			. ' xmlns:dcterms="http://purl.org/dc/terms/"><dc:title></dc:title><dc:creator>Alice</dc:creator>'
			. '<cp:keywords>Work/Reports; Draft, draft</cp:keywords><dc:description>Notes</dc:description>'
			. '<dcterms:created>2024-05-01T10:00:00Z</dcterms:created></cp:coreProperties>');
		self::assertSame(['Work/Reports', 'Draft'], $metadata->tags);
		self::assertSame(['description' => 'Notes', 'creators' => ['Alice'], 'created' => '2024-05-01T10:00:00Z'], $metadata->details);
	}

	public function testWithoutProperties(): void {
		self::assertEquals(new Metadata(), self::read('content.xml', '<a/>'));
	}

	public function testDamagedFiles(): void {
		foreach (['<a', '<!DOCTYPE a [<!ENTITY b "c">]><a>&b;</a>'] as $xml) {
			try {
				self::read('meta.xml', $xml);
				self::fail('Accepted damaged properties');
			} catch (UnsupportedException) {
				$this->addToAssertionCount(1);
			}
		}
		$this->expectException(UnsupportedException::class);
		OfficeFile::read(__FILE__);
	}
}
