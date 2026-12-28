<?php

declare(strict_types=1);

use OCA\FileMetadata\Service\Merger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MergerTest extends TestCase {
	public static function cases(): array {
		return [
			// base, file, cloud, expected
			'first sync joins both' => [[], ['a'], ['b'], ['a', 'b']],
			'removed in file' => [['a', 'b'], ['a'], ['a', 'b'], ['a']],
			'removed in cloud comes back' => [['a', 'b'], ['a', 'b'], ['b'], ['a', 'b']],
			'added in cloud stays' => [['a'], ['a', 'b'], ['a', 'c'], ['a', 'b', 'c']],
			'case does not matter' => [['People/Al'], ['People/Al'], ['people/al'], ['People/Al']],
			'numeric tag' => [['2024'], ['2024'], ['2024'], ['2024']],
		];
	}

	#[DataProvider('cases')]
	public function testMerge(array $base, array $file, array $cloud, array $expected): void {
		$result = array_values(Merger::merge(Merger::key($base), Merger::key($file), Merger::key($cloud)));
		sort($result);
		self::assertSame($expected, $result);
	}
}
