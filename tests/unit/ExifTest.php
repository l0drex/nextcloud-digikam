<?php

declare(strict_types=1);

use OCA\ProPhoto\Metadata\Exif;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExifTest extends TestCase {
	/** EXIF data with an orientation and a date, in both byte orders */
	public static function tiff(bool $little, string $date): string {
		$s = $little ? 'v' : 'n';
		$l = $little ? 'V' : 'N';
		return ($little ? 'II' : 'MM') . pack($s, 42) . pack($l, 8)
			. pack($s, 2) . pack("$s$s$l$s$s", 0x0112, 3, 1, 6, 0) . pack("$s$s$l$l", 0x8769, 4, 1, 38) . pack($l, 0)
			. pack($s, 1) . pack("$s$s$l$l", 0x9003, 2, 20, 56) . pack($l, 0)
			. $date . "\0";
	}

	public function testRead(): void {
		foreach ([true, false] as $little) {
			$exif = new Exif(self::tiff($little, '2024:05:31 12:30:05'));
			self::assertSame(6, $exif->orientation());
			self::assertSame(gmmktime(12, 30, 5, 5, 31, 2024), $exif->taken());
		}
	}

	public function testDamaged(): void {
		$tiff = self::tiff(true, '2024:05:31 12:30:05');
		for ($length = 0; $length < strlen($tiff) - 1; $length++) {
			$exif = new Exif(substr($tiff, 0, $length));
			$exif->orientation();
			self::assertTrue($exif->taken() === null || $length > 60);
		}
		self::assertNull((new Exif('RIFF of another file'))->taken());
	}

	public static function dates(): array {
		return [
			['2024-05-31T12:30:05+02:00', gmmktime(12, 30, 5, 5, 31, 2024)],
			['2024-05-31T12:30', gmmktime(12, 30, 0, 5, 31, 2024)],
			['2024-05-31', gmmktime(0, 0, 0, 5, 31, 2024)],
			['1965:01:02 03:04:05', gmmktime(3, 4, 5, 1, 2, 1965)],
			['0000:00:00 00:00:00', null],
			['2024:02:31 00:00:00', null],
			['2999:01:01 00:00:00', null],
			['    :  :     :  :  ', null],
			['2024', null],
			['', null],
		];
	}

	#[DataProvider('dates')]
	public function testTimestamp(string $date, ?int $expected): void {
		self::assertSame($expected, Exif::timestamp($date));
	}
}
