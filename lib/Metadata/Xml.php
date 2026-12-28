<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Metadata;

/** Parses XML from files that nobody has checked */
final class Xml {
	/** @return \DOMDocument|null null if it is damaged */
	public static function parse(string $xml): ?\DOMDocument {
		if (stripos($xml, '<!DOCTYPE') !== false) {
			throw new UnsupportedException('The metadata contains a document type definition');
		}
		$dom = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			return $xml !== '' && $dom->loadXML($xml, LIBXML_NONET) ? $dom : null;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}
}
