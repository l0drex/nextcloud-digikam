<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Service;

use OCP\Files\File;
use OCP\Image;
use OCP\IPreview;

/** Cuts a face out of a photo. */
class FaceImage {
	private const SIZE = 512;
	private const MAX_PREVIEW = 4096;
	/** Side of the square around a face, compared to the face. The same as in FaceCrop.vue. */
	private const MARGIN = 1.5;

	public function __construct(
		private IPreview $previews,
	) {
	}

	/**
	 * @param array{x: float, y: float, w: float, h: float} $face on the upright image
	 * @throws \Exception if Nextcloud cannot show this file
	 */
	public function jpeg(File $file, array $face): string {
		// Large enough that a small face is still sharp
		$size = (int)min(self::MAX_PREVIEW, max(self::SIZE, ceil(self::SIZE / (max($face['w'], $face['h']) * self::MARGIN))));
		$preview = $this->previews->getPreview($file, $size, $size);
		$image = new Image();
		if ($image->loadFromData($preview->getContent()) === false) {
			throw new \RuntimeException('The preview cannot be read');
		}
		[$x, $y, $side] = self::square($face, $image->width(), $image->height());
		$cut = $image->cropCopy($x, $y, $side, $side);
		if ($side > self::SIZE) {
			$cut->resize(self::SIZE);
		}
		ob_start();
		$ok = imagejpeg($cut->resource(), null, 88);
		$jpeg = (string)ob_get_clean();
		if (!$ok || $jpeg === '') {
			throw new \RuntimeException('The face could not be cut out');
		}
		return $jpeg;
	}

	/**
	 * @param array{x: float, y: float, w: float, h: float} $face
	 * @return array{0: int, 1: int, 2: int} left, top and side in pixels, never outside the image
	 */
	public static function square(array $face, int $width, int $height): array {
		$side = max(1, (int)min(max($face['w'] * $width, $face['h'] * $height) * self::MARGIN, $width, $height));
		$start = static fn (float $centre, int $length): int => (int)max(0, min(round($centre * $length - $side / 2), $length - $side));
		return [$start($face['x'] + $face['w'] / 2, $width), $start($face['y'] + $face['h'] / 2, $height), $side];
	}
}
