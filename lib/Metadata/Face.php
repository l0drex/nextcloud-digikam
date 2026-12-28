<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Metadata;

/**
 * A face region: centre and size, normalised to 0..1, relative to the image as
 * it is stored, i.e. before the EXIF orientation is applied. That is what
 * digiKam writes.
 */
final class Face {
	private const TOLERANCE = 0.005;

	public function __construct(
		public readonly string $name,
		public readonly float $x,
		public readonly float $y,
		public readonly float $w,
		public readonly float $h,
	) {
	}

	public function sameRegion(self $other): bool {
		return abs($this->x - $other->x) < self::TOLERANCE
			&& abs($this->y - $other->y) < self::TOLERANCE
			&& abs($this->w - $other->w) < self::TOLERANCE
			&& abs($this->h - $other->h) < self::TOLERANCE;
	}

	/**
	 * Top-left corner and size on the upright image, as previews show it.
	 *
	 * @return array{x: float, y: float, w: float, h: float}
	 */
	public function toDisplay(int $orientation): array {
		[$x, $y] = match ($orientation) {
			2 => [1 - $this->x, $this->y],
			3 => [1 - $this->x, 1 - $this->y],
			4 => [$this->x, 1 - $this->y],
			5 => [$this->y, $this->x],
			6 => [1 - $this->y, $this->x],
			7 => [1 - $this->y, 1 - $this->x],
			8 => [$this->y, 1 - $this->x],
			default => [$this->x, $this->y],
		};
		[$w, $h] = $orientation >= 5 && $orientation <= 8 ? [$this->h, $this->w] : [$this->w, $this->h];
		return ['x' => $x - $w / 2, 'y' => $y - $h / 2, 'w' => $w, 'h' => $h];
	}
}
