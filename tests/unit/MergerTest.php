<?php

declare(strict_types=1);

use OCA\DigikamSync\Service\Merger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MergerTest extends TestCase {
	public static function cases(): array {
		return [
			// base, file, cloud, two-way, expected
			'first sync joins both' => [[], ['a'], ['b'], true, ['a', 'b']],
			'removed in file' => [['a', 'b'], ['a'], ['a', 'b'], true, ['a']],
			'removed in cloud' => [['a', 'b'], ['a', 'b'], ['b'], true, ['b']],
			'added on both sides' => [['a'], ['a', 'b'], ['a', 'c'], true, ['a', 'b', 'c']],
			'one-way: file wins' => [['a'], ['a'], [], false, ['a']],
			'one-way: cloud-only tag stays' => [['a'], [], ['a', 'c'], false, ['c']],
			'case does not matter' => [['People/Al'], ['People/Al'], ['people/al'], true, ['People/Al']],
			'numeric tag' => [['2024'], ['2024'], ['2024'], true, ['2024']],
			'rating changed in file' => [['digiKam/Rating/3'], ['digiKam/Rating/5'], ['digiKam/Rating/3'], true, ['digiKam/Rating/5']],
			'rating added in cloud' => [['digiKam/Rating/3'], ['digiKam/Rating/3'], ['digiKam/Rating/3', 'digiKam/Rating/5'], true, ['digiKam/Rating/5']],
			'rating changed on both sides' => [['digiKam/Rating/1'], ['digiKam/Rating/2'], ['digiKam/Rating/3'], true, ['digiKam/Rating/2']],
			'one-way: only the file rates' => [[], ['digiKam/Rating/2'], ['digiKam/Rating/3'], false, ['digiKam/Rating/2']],
		];
	}

	#[DataProvider('cases')]
	public function testMerge(array $base, array $file, array $cloud, bool $twoWay, array $expected): void {
		$result = array_values(Merger::merge(Merger::key($base), Merger::key($file), Merger::key($cloud), $twoWay));
		sort($result);
		self::assertSame($expected, $result);
	}
}
