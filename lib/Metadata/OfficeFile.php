<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Metadata;

/** Reads the document properties of OpenDocument and Microsoft Office files, which are ZIP archives */
final class OfficeFile {
	private const MAX_XML = 1048576;
	private const DC = 'http://purl.org/dc/elements/1.1/';
	private const DCTERMS = 'http://purl.org/dc/terms/';
	private const ODF = 'urn:oasis:names:tc:opendocument:xmlns:meta:1.0';
	private const OOXML = 'http://schemas.openxmlformats.org/package/2006/metadata/core-properties';

	public static function isSupported(string $mimeType): bool {
		return (str_starts_with($mimeType, 'application/vnd.oasis.opendocument.') && !str_ends_with($mimeType, '-flat-xml'))
			|| str_starts_with($mimeType, 'application/vnd.openxmlformats-officedocument.');
	}

	public static function read(string $path): Metadata {
		$zip = new \ZipArchive();
		if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
			throw new UnsupportedException('The document is damaged or encrypted');
		}
		try {
			$odf = $zip->getFromName('meta.xml', self::MAX_XML);
			$ooxml = $odf === false ? $zip->getFromName('docProps/core.xml', self::MAX_XML) : false;
		} finally {
			$zip->close();
		}
		return match (true) {
			$odf !== false => self::openDocument($odf),
			$ooxml !== false => self::microsoft($ooxml),
			// The properties are optional
			default => new Metadata(),
		};
	}

	private static function openDocument(string $xml): Metadata {
		$dom = self::parse($xml);
		$creators = self::texts($dom, self::ODF, 'initial-creator') ?: self::texts($dom, self::DC, 'creator');
		return new Metadata(
			tags: Metadata::cleanTags(self::texts($dom, self::ODF, 'keyword')),
			details: self::details($dom, $creators, self::texts($dom, self::ODF, 'creation-date')),
		);
	}

	private static function microsoft(string $xml): Metadata {
		$dom = self::parse($xml);
		$keywords = implode(';', self::texts($dom, self::OOXML, 'keywords'));
		return new Metadata(
			tags: Metadata::cleanTags(Metadata::splitKeywords($keywords)),
			details: self::details($dom, self::texts($dom, self::DC, 'creator'), self::texts($dom, self::DCTERMS, 'created')),
		);
	}

	/**
	 * @param list<string> $creators
	 * @param list<string> $created
	 */
	private static function details(\DOMDocument $dom, array $creators, array $created): array {
		return Metadata::cleanDetails([
			'title' => self::texts($dom, self::DC, 'title')[0] ?? null,
			'description' => self::texts($dom, self::DC, 'description')[0] ?? null,
			'creators' => $creators,
			'created' => $created[0] ?? null,
		]);
	}

	private static function parse(string $xml): \DOMDocument {
		return Xml::parse($xml) ?? throw new UnsupportedException('The document properties are damaged');
	}

	/** @return list<string> */
	private static function texts(\DOMDocument $dom, string $ns, string $name): array {
		return array_map(static fn (\DOMNode $n): string => (string)$n->textContent, iterator_to_array($dom->getElementsByTagNameNS($ns, $name), false));
	}
}
