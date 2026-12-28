<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Tests;

use OCA\FileMetadata\Service\TagTree;
use PHPUnit\Framework\TestCase;

class TagTreeTest extends TestCase {
	public function testNestedTags(): void {
		$tree = new TagTree([
			1 => ['Places/Germany/Köln', 'Places/Germany/Berlin'],
			2 => ['places/germany'],
			3 => ['Places/France', '2024'],
		]);
		self::assertSame([
			['path' => '2024', 'count' => 1],
			['path' => 'Places', 'count' => 3],
			['path' => 'Places/France', 'count' => 1],
			['path' => 'Places/Germany', 'count' => 2],
			['path' => 'Places/Germany/Berlin', 'count' => 1],
			['path' => 'Places/Germany/Köln', 'count' => 1],
		], $tree->counts());
		self::assertSame([3, 2, 1], $tree->files('Places'));
		self::assertSame([2, 1], $tree->files('PLACES/Germany'));
		self::assertSame([3], $tree->files('2024'));
		self::assertSame([], $tree->files('Germany'));
	}
}
