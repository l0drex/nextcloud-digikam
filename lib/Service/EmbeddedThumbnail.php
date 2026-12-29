<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Service;

use OCP\Files\File;

/** The small picture that cameras store inside a photo. Much faster than a preview, which needs the whole photo. */
class EmbeddedThumbnail {
	public function __construct(
		private PhotoFile $photos,
	) {
	}

	/**
	 * @param bool $large the largest picture inside the file, RAW files often have one that fills a screen
	 * @return string|null an upright JPEG
	 */
	public function jpeg(File $file, bool $large = false): ?string {
		$exif = $this->photos->exif($file);
		$images = $exif?->images() ?? [];
		return $images === [] ? null : self::prepare($images[$large ? count($images) - 1 : 0], $exif->orientation(), $exif->size());
	}

	/** @param array{0: int, 1: int}|null $size width and height of the photo, before it is turned upright */
	public static function prepare(string $jpeg, int $orientation, ?array $size): ?string {
		$info = @getimagesizefromstring($jpeg);
		if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
			return null;
		}
		$cut = $size === null ? null : self::withoutBars($info[0], $info[1], ...$size);
		if ($orientation === 1 && $cut === null) {
			return $jpeg;
		}
		$image = @imagecreatefromstring($jpeg);
		if ($image !== false && $cut !== null) {
			$image = imagecrop($image, $cut);
		}
		if ($image !== false) {
			$image = match ($orientation) {
				3 => imagerotate($image, 180, 0),
				5, 6 => imagerotate($image, 270, 0),
				7, 8 => imagerotate($image, 90, 0),
				default => $image,
			};
		}
		if ($image === false) {
			return null;
		}
		if (in_array($orientation, [2, 5, 7], true)) {
			imageflip($image, IMG_FLIP_HORIZONTAL);
		} elseif ($orientation === 4) {
			imageflip($image, IMG_FLIP_VERTICAL);
		}
		ob_start();
		$ok = imagejpeg($image, null, 85);
		$result = (string)ob_get_clean();
		return $ok && $result !== '' ? $result : null;
	}

	/**
	 * Most thumbnails are 160x120. Photos with another shape have black bars there.
	 *
	 * @return array{x: int, y: int, width: int, height: int}|null null if there are none
	 */
	private static function withoutBars(int $width, int $height, int $photoWidth, int $photoHeight): ?array {
		$ratio = ($photoWidth / $photoHeight) / ($width / $height);
		// If the difference is large, the photo was probably edited and the size is not right
		if (abs($ratio - 1) < 0.02 || $ratio > 1.5 || $ratio < 1 / 1.5) {
			return null;
		}
		$cutWidth = min($width, (int)round($width * $ratio));
		$cutHeight = min($height, (int)round($height / $ratio));
		return ['x' => intdiv($width - $cutWidth, 2), 'y' => intdiv($height - $cutHeight, 2), 'width' => $cutWidth, 'height' => $cutHeight];
	}
}
