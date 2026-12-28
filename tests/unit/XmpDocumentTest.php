<?php

declare(strict_types=1);

use OCA\FileMetadata\Metadata\Metadata;
use OCA\FileMetadata\Metadata\XmpDocument;
use PHPUnit\Framework\TestCase;

final class XmpDocumentTest extends TestCase {
	private static function read(string $properties): Metadata {
		return (new XmpDocument('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:xmp="http://ns.adobe.com/xap/1.0/"'
			. ' xmlns:pdf="http://ns.adobe.com/pdf/1.3/">' . $properties . '</rdf:Description></rdf:RDF></x:xmpmeta>'))->read();
	}

	public function testDetails(): void {
		$metadata = self::read('<dc:title><rdf:Alt><rdf:li xml:lang="x-default">Title</rdf:li><rdf:li xml:lang="de">Titel</rdf:li></rdf:Alt></dc:title>'
			. '<dc:creator><rdf:Seq><rdf:li>Alice</rdf:li><rdf:li> </rdf:li><rdf:li>Bob</rdf:li></rdf:Seq></dc:creator>'
			. '<dc:rights>CC0</dc:rights><xmp:CreateDate>2024-05-01</xmp:CreateDate>');
		self::assertSame(['title' => 'Title', 'creators' => ['Alice', 'Bob'], 'copyright' => 'CC0', 'created' => '2024-05-01'], $metadata->details);
	}

	public function testPdfKeywords(): void {
		self::assertSame(['Work/Reports', 'Draft'], self::read('<pdf:Keywords>Work/Reports, Draft</pdf:Keywords>')->tags);
	}
}
