<?php

declare(strict_types=1);

use OCA\ProPhoto\Service\FaceImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FaceImageTest extends TestCase {
	public static function faces(): array {
		return [
			'in the middle' => [[.4, .4, .2, .2], 1000, 1000, [350, 350, 300]],
			'landscape' => [[.4, .4, .1, .2], 2000, 1000, [750, 350, 300]],
			'in the top left corner' => [[0, 0, .2, .2], 1000, 1000, [0, 0, 300]],
			'in the bottom right corner' => [[.8, .8, .2, .2], 1000, 1000, [700, 700, 300]],
			'larger than the image is high' => [[.2, 0, .5, 1], 2000, 1000, [400, 0, 1000]],
			'partly outside' => [[-.1, .5, .2, .2], 1000, 1000, [0, 450, 300]],
		];
	}

	#[DataProvider('faces')]
	public function testSquare(array $face, int $width, int $height, array $expected): void {
		self::assertSame($expected, FaceImage::square(array_combine(['x', 'y', 'w', 'h'], $face), $width, $height));
	}
}
