<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Metadata;

/**
 * Reads the parts of an XMP packet that digiKam uses for tags, labels and faces.
 */
final class XmpDocument {
	private const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
	private const DIGIKAM = 'http://www.digikam.org/ns/1.0/';
	private const MS = 'http://ns.microsoft.com/photo/1.0/';
	private const LR = 'http://ns.adobe.com/lightroom/1.0/';
	private const MEDIAPRO = 'http://ns.iview-multimedia.com/mediapro/1.0/';
	private const DC = 'http://purl.org/dc/elements/1.1/';
	private const XMP = 'http://ns.adobe.com/xap/1.0/';
	private const EXIF = 'http://ns.adobe.com/exif/1.0/';
	private const EXIF_EX = 'http://cipa.jp/exif/1.0/';
	private const AUX = 'http://ns.adobe.com/exif/1.0/aux/';
	private const TIFF = 'http://ns.adobe.com/tiff/1.0/';
	private const PHOTOSHOP = 'http://ns.adobe.com/photoshop/1.0/';
	private const MWG = 'http://www.metadataworkinggroup.com/schemas/regions/';
	private const AREA = 'http://ns.adobe.com/xmp/sType/Area#';
	private const DIM = 'http://ns.adobe.com/xap/1.0/sType/Dimensions#';
	private const MP = 'http://ns.microsoft.com/photo/1.2/';
	private const MPRI = 'http://ns.microsoft.com/photo/1.2/t/RegionInfo#';
	private const MPREG = 'http://ns.microsoft.com/photo/1.2/t/Region#';

	/** Hierarchical tag lists in the order digiKam reads them: namespace, name, separator */
	private const TAG_LISTS = [
		[self::DIGIKAM, 'TagsList', '/'],
		[self::MS, 'LastKeywordXMP', '/'],
		[self::LR, 'hierarchicalSubject', '|'],
		[self::MEDIAPRO, 'CatalogSets', '|'],
	];

	private const COLOR_NAMES = [
		1 => 'Red', 2 => 'Orange', 3 => 'Yellow', 4 => 'Green', 5 => 'Blue',
		6 => 'Magenta', 7 => 'Gray', 8 => 'Black', 9 => 'White',
	];

	private \DOMElement $rdf;

	public function __construct(?string $packet = null) {
		$packet = $packet === null ? '' : trim($packet, "\0 \t\r\n");
		if ($packet === '') {
			$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="' . self::RDF . '"/></x:xmpmeta>';
		}
		if (stripos($packet, '<!DOCTYPE') !== false) {
			throw new UnsupportedException('XMP packet contains a document type definition');
		}
		$dom = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			$loaded = $dom->loadXML($packet, LIBXML_NONET);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
		$rdf = $loaded ? $dom->getElementsByTagNameNS(self::RDF, 'RDF')->item(0) : null;
		if (!$rdf instanceof \DOMElement) {
			throw new UnsupportedException('XMP packet is damaged');
		}
		$this->rdf = $rdf;
	}

	/** @param Exif|null $exif every camera writes this, so it comes first */
	public function read(int $orientation = 1, ?Exif $exif = null): PhotoMetadata {
		return new PhotoMetadata(
			$this->tags(),
			$this->labels(),
			$this->faces(),
			$orientation,
			$exif?->taken() ?? $this->taken(),
			$exif?->camera() ?? Exif::cameraName($this->text(self::TIFF, 'Make'), $this->text(self::TIFF, 'Model')),
			$exif?->lens()
				?? Exif::lensName($this->text(self::EXIF_EX, 'LensMake'), $this->text(self::EXIF_EX, 'LensModel'))
				?? Exif::lensName(null, $this->text(self::AUX, 'Lens')),
		);
	}

	private function text(string $ns, string $name): ?string {
		$text = trim((string)$this->getValue($ns, $name));
		return $text === '' ? null : $text;
	}

	private function taken(): ?int {
		foreach ([[self::EXIF, 'DateTimeOriginal'], [self::PHOTOSHOP, 'DateCreated'], [self::XMP, 'CreateDate']] as [$ns, $name]) {
			$date = Exif::timestamp(trim((string)$this->getValue($ns, $name)));
			if ($date !== null) {
				return $date;
			}
		}
		return null;
	}

	public static function leaf(string $path): string {
		$pos = strrpos($path, '/');
		return $pos === false ? $path : substr($path, $pos + 1);
	}

	// ---- tags

	/** @return list<string> */
	private function tags(): array {
		foreach (self::TAG_LISTS as [$ns, $name, $separator]) {
			$list = $this->getList($ns, $name);
			if ($list !== []) {
				return $this->cleanTags(array_map(
					static fn (string $tag): string => $separator === '/' ? $tag : str_replace($separator, '/', $tag),
					$list,
				));
			}
		}
		return $this->cleanTags($this->getList(self::DC, 'subject'));
	}

	/**
	 * @param list<string> $tags
	 * @return list<string>
	 */
	private function cleanTags(array $tags): array {
		$result = [];
		foreach ($tags as $tag) {
			$tag = trim($tag, "/ \t\r\n");
			// digiKam's own bookkeeping, e.g. "scanned for faces"
			if ($tag === '' || preg_match('/^_?_?digikam_(internal|root)/i', $tag)) {
				continue;
			}
			$result[mb_strtolower($tag)] ??= $tag;
		}
		return array_values($result);
	}

	// ---- labels

	/** @return array<string, int> */
	private function labels(): array {
		$color = $this->getValue(self::DIGIKAM, 'ColorLabel');
		if ($color === null) {
			$name = $this->getValue(self::XMP, 'Label');
			$color = $name === null ? 0 : (int)array_search(ucfirst(strtolower(trim($name))), self::COLOR_NAMES, true);
		}
		$labels = [
			Labels::RATING => (int)$this->getValue(self::XMP, 'Rating'),
			Labels::COLOR => (int)$color,
			Labels::PICK => (int)$this->getValue(self::DIGIKAM, 'PickLabel'),
		];
		return array_filter($labels, static fn (int $v, string $k): bool => $v > 0 && Labels::isValid($k, $v), ARRAY_FILTER_USE_BOTH);
	}

	// ---- faces

	/** @return list<Face> */
	private function faces(): array {
		$faces = $this->mwgFaces();
		return $faces !== [] ? $faces : $this->microsoftFaces();
	}

	/** @return list<Face> */
	private function mwgFaces(): array {
		$regions = $this->find(self::MWG, 'Regions');
		if (!$regions instanceof \DOMElement) {
			return [];
		}
		$width = $height = 0.0;
		$dimensions = $this->field($regions, self::MWG, 'AppliedToDimensions');
		if ($dimensions instanceof \DOMElement) {
			$width = (float)$this->fieldText($dimensions, self::DIM, 'w');
			$height = (float)$this->fieldText($dimensions, self::DIM, 'h');
		}
		$result = [];
		foreach ($this->items($this->field($regions, self::MWG, 'RegionList')) as $item) {
			$type = $this->fieldText($item, self::MWG, 'Type');
			$area = $this->field($item, self::MWG, 'Area');
			if (($type !== null && strcasecmp($type, 'Face') !== 0) || !$area instanceof \DOMElement) {
				continue;
			}
			$values = array_map(fn (string $f): float => (float)$this->fieldText($area, self::AREA, $f), ['x', 'y', 'w', 'h']);
			if ($this->fieldText($area, self::AREA, 'unit') === 'pixel') {
				if ($width <= 0 || $height <= 0) {
					continue;
				}
				$values = [$values[0] / $width, $values[1] / $height, $values[2] / $width, $values[3] / $height];
			}
			$face = $this->face((string)$this->fieldText($item, self::MWG, 'Name'), $values);
			if ($face !== null) {
				$result[] = $face;
			}
		}
		return $result;
	}

	/** @return list<Face> */
	private function microsoftFaces(): array {
		$info = $this->find(self::MP, 'RegionInfo');
		if (!$info instanceof \DOMElement) {
			return [];
		}
		$result = [];
		foreach ($this->items($this->field($info, self::MPRI, 'Regions')) as $item) {
			$values = array_map('floatval', explode(',', (string)$this->fieldText($item, self::MPREG, 'Rectangle')));
			if (count($values) !== 4) {
				continue;
			}
			[$x, $y, $w, $h] = $values;
			$face = $this->face((string)$this->fieldText($item, self::MPREG, 'PersonDisplayName'), [$x + $w / 2, $y + $h / 2, $w, $h]);
			if ($face !== null) {
				$result[] = $face;
			}
		}
		return $result;
	}

	/** @param list<float> $values */
	private function face(string $name, array $values): ?Face {
		[$x, $y, $w, $h] = $values;
		if ($w <= 0 || $h <= 0 || $w > 1.01 || $h > 1.01 || $x < 0 || $x > 1 || $y < 0 || $y > 1) {
			return null;
		}
		return new Face(trim($name), $x, $y, $w, $h);
	}

	// ---- RDF access. A property may be an attribute or an element, both are valid.

	/** @return list<\DOMElement> */
	private function elements(\DOMNode $node): array {
		return array_values(array_filter(iterator_to_array($node->childNodes, false), static fn ($n) => $n instanceof \DOMElement));
	}

	private function child(\DOMElement $parent, string $ns, string $name): ?\DOMElement {
		foreach ($this->elements($parent) as $element) {
			if ($element->namespaceURI === $ns && $element->localName === $name) {
				return $element;
			}
		}
		return null;
	}

	private function find(string $ns, string $name): \DOMElement|\DOMAttr|null {
		foreach ($this->elements($this->rdf) as $description) {
			$found = $description->getAttributeNodeNS($ns, $name) ?: $this->child($description, $ns, $name);
			if ($found) {
				return $found;
			}
		}
		return null;
	}

	/** Field of a struct, which may be wrapped in an rdf:Description */
	private function field(\DOMElement $struct, string $ns, string $name): \DOMElement|\DOMAttr|null {
		$found = $struct->getAttributeNodeNS($ns, $name) ?: $this->child($struct, $ns, $name);
		if ($found) {
			return $found;
		}
		$wrapped = $this->child($struct, self::RDF, 'Description');
		return $wrapped === null ? null : $this->field($wrapped, $ns, $name);
	}

	private function fieldText(\DOMElement $struct, string $ns, string $name): ?string {
		return $this->field($struct, $ns, $name)?->textContent;
	}

	/** @return list<\DOMElement> */
	private function items(\DOMElement|\DOMAttr|null $property): array {
		if (!$property instanceof \DOMElement) {
			return [];
		}
		foreach (['Bag', 'Seq', 'Alt'] as $container) {
			$list = $this->child($property, self::RDF, $container);
			if ($list !== null) {
				return array_values(array_filter($this->elements($list), static fn ($e) => $e->localName === 'li'));
			}
		}
		return [];
	}

	private function getValue(string $ns, string $name): ?string {
		return $this->find($ns, $name)?->textContent;
	}

	/** @return list<string> */
	private function getList(string $ns, string $name): array {
		return array_map(static fn (\DOMElement $li): string => $li->textContent, $this->items($this->find($ns, $name)));
	}
}
