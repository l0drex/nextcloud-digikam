<?php

declare(strict_types=1);

use OCA\FileMetadata\Metadata\Face;
use PHPUnit\Framework\TestCase;

final class FaceTest extends TestCase {
	/** Real digiKam values: region in the file and the rectangle digiKam shows on the upright image */
	public function testOrientation(): void {
		$cases = [
			[1, 6000, 4000, [0.458083, 0.213, 0.0645, 0.121], [2555, 610, 387, 484]],
			[3, 4032, 3024, [0.404886, 0.254299, 0.0404266, 0.0753968], [2318, 2141, 163, 228]],
			[6, 3024, 4032, [0.220238, 0.546462, 0.0625, 0.0618386], [1278, 762, 187, 252]],
			[8, 4000, 6000, [0.598417, 0.595625, 0.0605, 0.07275], [2237, 2228, 291, 363]],
		];
		foreach ($cases as [$orientation, $width, $height, $region, $expected]) {
			$d = (new Face('x', ...$region))->toDisplay($orientation);
			$actual = [$d['x'] * $width, $d['y'] * $height, $d['w'] * $width, $d['h'] * $height];
			foreach ($expected as $i => $value) {
				self::assertEqualsWithDelta($value, $actual[$i], 2, "orientation $orientation, value $i");
			}
		}
	}
}
