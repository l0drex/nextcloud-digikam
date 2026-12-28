<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Metadata;

/**
 * The parts of an XMP packet that digiKam uses for tags, labels and faces.
 * Everything else in the packet is carried over unchanged.
 */
final class XmpDocument {
	private const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
	private const DIGIKAM = 'http://www.digikam.org/ns/1.0/';
	private const MS = 'http://ns.microsoft.com/photo/1.0/';
	private const LR = 'http://ns.adobe.com/lightroom/1.0/';
	private const MEDIAPRO = 'http://ns.iview-multimedia.com/mediapro/1.0/';
	private const ACDSEE = 'http://ns.acdsee.com/iptc/1.0/';
	private const DC = 'http://purl.org/dc/elements/1.1/';
	private const XMP = 'http://ns.adobe.com/xap/1.0/';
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

	private \DOMDocument $dom;
	private \DOMElement $rdf;

	public function __construct(?string $packet = null) {
		$packet = $packet === null ? '' : trim($packet, "\0 \t\r\n");
		if ($packet === '') {
			$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="' . self::RDF . '"/></x:xmpmeta>';
		}
		if (stripos($packet, '<!DOCTYPE') !== false) {
			throw new UnsupportedException('XMP packet contains a document type definition');
		}
		$this->dom = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			$loaded = $this->dom->loadXML($packet, LIBXML_NONET);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
		$rdf = $loaded ? $this->dom->getElementsByTagNameNS(self::RDF, 'RDF')->item(0) : null;
		if (!$rdf instanceof \DOMElement) {
			throw new UnsupportedException('XMP packet is damaged');
		}
		$this->rdf = $rdf;
	}

	public function toPacket(): string {
		$xml = '';
		foreach ($this->dom->childNodes as $node) {
			if ($node instanceof \DOMElement) {
				$xml .= $this->dom->saveXML($node);
			}
		}
		return "<?xpacket begin=\"\u{FEFF}\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n" . $xml . "\n<?xpacket end=\"w\"?>";
	}

	public function read(int $orientation = 1): PhotoMetadata {
		return new PhotoMetadata($this->tags(), $this->labels(), $this->faces(), $orientation);
	}

	public function apply(MetadataChange $change): void {
		$addTags = $removeTags = [];
		$labels = [];
		foreach ($change->remove as $path) {
			$label = Labels::fromPath($path);
			if ($label === null) {
				$removeTags[] = $path;
			} else {
				$labels[$label[0]] = 0;
			}
		}
		foreach ($change->add as $path) {
			$label = Labels::fromPath($path);
			if ($label === null) {
				$addTags[] = $path;
			} else {
				$labels[$label[0]] = $label[1];
			}
		}
		foreach ($change->faces as [$face, $name]) {
			$this->changeFace($face, $name);
		}
		if ($addTags !== [] || $removeTags !== []) {
			$this->changeTags($addTags, $removeTags);
		}
		foreach ($labels as $kind => $value) {
			$this->setLabel($kind, $value);
		}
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

	/**
	 * @param list<string> $add
	 * @param list<string> $remove
	 */
	private function changeTags(array $add, array $remove): void {
		$current = $this->tags();
		$lower = static fn (array $paths): array => array_map('mb_strtolower', $paths);
		$removed = $lower($remove);
		$target = array_values(array_filter($current, static fn ($t) => !in_array(mb_strtolower($t), $removed, true)));
		foreach ($add as $path) {
			if (!in_array(mb_strtolower($path), $lower($target), true)) {
				$target[] = $path;
			}
		}
		// Keep bookkeeping entries, which tags() hides
		$internal = array_values(array_filter(
			$this->getList(self::DIGIKAM, 'TagsList'),
			fn (string $tag): bool => trim($tag) !== '' && $this->cleanTags([$tag]) === [],
		));

		foreach (self::TAG_LISTS as $i => [$ns, $name, $separator]) {
			if ($i > 0 && $this->find($ns, $name) === null) {
				continue;
			}
			$list = array_map(static fn (string $tag): string => str_replace('/', $separator, $tag), $target);
			$this->setList($ns, $name, $i === 0 ? array_merge($internal, $list) : $list);
		}

		// dc:subject is flat and may hold keywords from other programs, so only touch what changed
		$leaves = $lower(array_map(self::leaf(...), $target));
		$gone = $lower(array_merge($remove, array_map(self::leaf(...), $remove)));
		$subject = array_values(array_filter(
			$this->getList(self::DC, 'subject'),
			static fn (string $s): bool => !in_array(mb_strtolower($s), $gone, true) || in_array(mb_strtolower($s), $leaves, true),
		));
		foreach ($add as $path) {
			if (!in_array(mb_strtolower(self::leaf($path)), $lower($subject), true)) {
				$subject[] = self::leaf($path);
			}
		}
		$this->setList(self::DC, 'subject', $subject);

		// An old copy of the tags in a nested format, which would now be wrong
		$this->remove(self::ACDSEE, 'categories');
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
		return array_filter($labels, static fn (int $v, string $k): bool => Labels::toPath($k, $v) !== null, ARRAY_FILTER_USE_BOTH);
	}

	private function setLabel(string $kind, int $value): void {
		switch ($kind) {
			case Labels::RATING:
				$this->setValue(self::XMP, 'Rating', (string)$value);
				if ($this->getValue(self::MS, 'Rating') !== null) {
					$this->setValue(self::MS, 'Rating', (string)[0, 1, 25, 50, 75, 99][$value]);
				}
				break;
			case Labels::COLOR:
				$this->setValue(self::DIGIKAM, 'ColorLabel', (string)$value);
				if ($this->getValue(self::XMP, 'Label') !== null) {
					$value === 0
						? $this->remove(self::XMP, 'Label')
						: $this->setValue(self::XMP, 'Label', self::COLOR_NAMES[$value]);
				}
				break;
			case Labels::PICK:
				$this->setValue(self::DIGIKAM, 'PickLabel', (string)$value);
				break;
		}
	}

	// ---- faces

	/** @return list<Face> */
	private function faces(): array {
		$faces = array_column($this->mwgFaces(), 1);
		return $faces !== [] ? $faces : array_column($this->microsoftFaces(), 1);
	}

	/** @return list<array{0: \DOMElement, 1: Face}> */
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
				$result[] = [$item, $face];
			}
		}
		return $result;
	}

	/** @return list<array{0: \DOMElement, 1: Face}> */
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
				$result[] = [$item, $face];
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

	private function changeFace(Face $target, string $name): void {
		foreach ([[$this->mwgFaces(), self::MWG, 'Name'], [$this->microsoftFaces(), self::MPREG, 'PersonDisplayName']] as [$faces, $ns, $field]) {
			foreach ($faces as [$item, $face]) {
				if ($face->name !== $target->name || !$face->sameRegion($target)) {
					continue;
				}
				if ($name === '') {
					$item->parentNode?->removeChild($item);
				} else {
					$node = $this->field($item, $ns, $field);
					if ($node === null) {
						$holder = $this->child($item, self::RDF, 'Description') ?? $item;
						if ($holder === $item && $item->getAttributeNS(self::RDF, 'parseType') !== 'Resource' && $this->elements($item) === []) {
							throw new UnsupportedException('Face region has an unknown structure');
						}
						$node = $holder->appendChild($this->dom->createElementNS($ns, $this->prefix($ns) . ':' . $field));
					}
					$this->setText($node, $name);
				}
				break;
			}
		}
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

	private function remove(string $ns, string $name): void {
		while (($node = $this->find($ns, $name)) !== null) {
			if ($node instanceof \DOMAttr) {
				$node->ownerElement?->removeAttributeNode($node);
			} else {
				$node->parentNode?->removeChild($node);
			}
		}
	}

	private function setText(\DOMNode $node, string $text): void {
		if ($node instanceof \DOMAttr) {
			$node->value = htmlspecialchars($text, ENT_XML1 | ENT_COMPAT, 'UTF-8');
			return;
		}
		while ($node->firstChild !== null) {
			$node->removeChild($node->firstChild);
		}
		$node->appendChild($this->dom->createTextNode($text));
	}

	private function setValue(string $ns, string $name, string $value): void {
		$this->setText($this->find($ns, $name) ?? $this->create($ns, $name), $value);
	}

	/** @param list<string> $values */
	private function setList(string $ns, string $name, array $values): void {
		$property = $this->find($ns, $name);
		$ordered = $property instanceof \DOMElement ? $this->child($property, self::RDF, 'Seq') !== null : $ns === self::DIGIKAM;
		$this->remove($ns, $name);
		if ($values === []) {
			return;
		}
		$list = $this->create($ns, $name)->appendChild($this->rdfElement($ordered ? 'Seq' : 'Bag'));
		foreach ($values as $value) {
			$this->setText($list->appendChild($this->rdfElement('li')), $value);
		}
	}

	private function create(string $ns, string $name): \DOMElement {
		$description = $this->child($this->rdf, self::RDF, 'Description');
		if ($description === null) {
			$description = $this->rdf->appendChild($this->rdfElement('Description'));
			$description->setAttributeNS(self::RDF, $this->rdfPrefix() . ':about', '');
		}
		return $description->appendChild($this->dom->createElementNS($ns, $this->prefix($ns) . ':' . $name));
	}

	private function rdfPrefix(): string {
		return $this->rdf->prefix ?: 'rdf';
	}

	private function rdfElement(string $name): \DOMElement {
		return $this->dom->createElementNS(self::RDF, $this->rdfPrefix() . ':' . $name);
	}

	private function prefix(string $ns): string {
		return match ($ns) {
			self::DIGIKAM => 'digiKam',
			self::MS => 'MicrosoftPhoto',
			self::LR => 'lr',
			self::MEDIAPRO => 'mediapro',
			self::DC => 'dc',
			self::XMP => 'xmp',
			self::MWG => 'mwg-rs',
			self::MPREG => 'MPReg',
			default => throw new \LogicException('No prefix for ' . $ns),
		};
	}
}
