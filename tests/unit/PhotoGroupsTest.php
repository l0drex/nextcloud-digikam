<?php

declare(strict_types=1);

use OCA\ProPhoto\Service\PhotoGroups;
use PHPUnit\Framework\TestCase;

final class PhotoGroupsTest extends TestCase {
	private static function file(string $name, string $mime, int $date = 0, int $parent = 1): array {
		return ['name' => $name, 'parent' => $parent, 'mime' => $mime, 'date' => $date];
	}

	public function testBuild(): void {
		$groups = PhotoGroups::build([
			1 => self::file('DSC1.ARW', 'image/x-dcraw', 100),
			2 => self::file('dsc1.jpg', 'image/jpeg', 100),
			3 => self::file('DSC1.jpg', 'image/jpeg', 300, 2),
			4 => self::file('DSC10.jpg', 'image/jpeg', 200),
			5 => self::file('DSC9.jpg', 'image/jpeg', 200),
			6 => self::file('DSC1.png', 'image/png', 100),
		]);
		self::assertSame([[3, 1], [4, 1], [5, 1], [2, 3]], array_map(static fn (array $g): array => [$g['id'], $g['count']], $groups));
	}

	public function testSort(): void {
		self::assertSame([4, 3, 2, 1], PhotoGroups::sort([
			1 => self::file('a.mov', 'video/quicktime'),
			2 => self::file('a.arw', 'image/x-dcraw'),
			3 => self::file('a.heic', 'image/heic'),
			4 => self::file('a.jpg', 'image/jpeg'),
		]));
	}

	public function testKey(): void {
		self::assertSame('img_1', PhotoGroups::key('IMG_1.JPG'));
		self::assertSame('a.b', PhotoGroups::key('A.b.jpg'));
		self::assertSame('.jpg', PhotoGroups::key('.jpg'));
		self::assertSame('ä', PhotoGroups::key('Ä'));
	}
}
