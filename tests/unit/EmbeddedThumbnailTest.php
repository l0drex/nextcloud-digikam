<?php

declare(strict_types=1);

use OCA\ProPhoto\Metadata\Exif;
use OCA\ProPhoto\Service\EmbeddedThumbnail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('gd')]
final class EmbeddedThumbnailTest extends TestCase {
	/** Black, with a red top left quarter */
	private static function jpeg(int $width, int $height): string {
		$image = imagecreatetruecolor($width, $height);
		imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, intdiv($height, 2) - 1, 0xFF0000);
		ob_start();
		imagejpeg($image, null, 95);
		return (string)ob_get_clean();
	}

	public static function orientations(): array {
		// Where the top left quarter is on the upright image: right, bottom
		return [[1, false, false], [2, true, false], [3, true, true], [4, false, true], [5, false, false], [6, true, false], [7, true, true], [8, false, true]];
	}

	#[DataProvider('orientations')]
	public function testOrientation(int $orientation, bool $right, bool $bottom): void {
		$image = imagecreatefromstring(EmbeddedThumbnail::prepare(self::jpeg(160, 120), $orientation, null));
		[$width, $height] = [imagesx($image), imagesy($image)];
		self::assertSame($orientation >= 5 ? [120, 160] : [160, 120], [$width, $height]);
		foreach ([false, true] as $x) {
			foreach ([false, true] as $y) {
				$red = imagecolorat($image, intdiv($width, 4) * ($x ? 3 : 1), intdiv($height, 4) * ($y ? 3 : 1)) >> 16 & 255;
				self::assertSame($x === $right && $y === $bottom, $red > 128);
			}
		}
	}

	public static function shapes(): array {
		return [
			'same shape' => [[4000, 3000], [160, 120]],
			'bars above and below' => [[6000, 4000], [160, 107]],
			'bars at the sides' => [[3000, 3000], [120, 120]],
			'size does not fit' => [[3000, 6000], [160, 120]],
			'unknown size' => [null, [160, 120]],
		];
	}

	#[DataProvider('shapes')]
	public function testBars(?array $size, array $expected): void {
		$info = getimagesizefromstring(EmbeddedThumbnail::prepare(self::jpeg(160, 120), 1, $size));
		self::assertSame($expected, [$info[0], $info[1]]);
	}

	public function testDamaged(): void {
		self::assertNull(EmbeddedThumbnail::prepare('no image', 1, null));
		self::assertNull(EmbeddedThumbnail::prepare('no image', 6, [3, 2]));
	}

	public function testFind(): void {
		$small = self::jpeg(16, 12);
		$large = self::jpeg(160, 120);
		$entries = static fn (int $at, int $length): string => pack('v', 2) . pack('vvVV', 0x0201, 4, 1, $at) . pack('vvVV', 0x0202, 4, 1, $length);
		$tiff = 'II' . pack('vV', 42, 8) . $entries(68, strlen($large)) . pack('V', 38) . $entries(68 + strlen($large), strlen($small)) . pack('V', 0);
		self::assertSame(68, strlen($tiff));
		self::assertSame([$small, $large], (new Exif($tiff . $large . $small))->images());
		// Cut off within the first one, so both are incomplete
		self::assertSame([], (new Exif($tiff . substr($large, 0, 100)))->images());
		self::assertSame([], (new Exif('RIFF of another file'))->images());
	}
}
