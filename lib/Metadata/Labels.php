<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Metadata;

/** Maps digiKam's rating, colour label and pick label to tag paths and back. */
final class Labels {
	public const RATING = 'rating';
	public const COLOR = 'color';
	public const PICK = 'pick';

	private const PATHS = [
		self::RATING => [
			1 => 'digiKam/Rating/1', 2 => 'digiKam/Rating/2', 3 => 'digiKam/Rating/3',
			4 => 'digiKam/Rating/4', 5 => 'digiKam/Rating/5',
		],
		self::COLOR => [
			1 => 'digiKam/Color/Red', 2 => 'digiKam/Color/Orange', 3 => 'digiKam/Color/Yellow',
			4 => 'digiKam/Color/Green', 5 => 'digiKam/Color/Blue', 6 => 'digiKam/Color/Magenta',
			7 => 'digiKam/Color/Gray', 8 => 'digiKam/Color/Black', 9 => 'digiKam/Color/White',
		],
		self::PICK => [
			1 => 'digiKam/Pick/Rejected', 2 => 'digiKam/Pick/Pending', 3 => 'digiKam/Pick/Accepted',
		],
	];

	public static function toPath(string $kind, int $value): ?string {
		return self::PATHS[$kind][$value] ?? null;
	}

	/** @return array{0: string, 1: int}|null kind and value, null for an ordinary tag */
	public static function fromPath(string $path): ?array {
		foreach (self::PATHS as $kind => $paths) {
			foreach ($paths as $value => $candidate) {
				if (strcasecmp($candidate, $path) === 0) {
					return [$kind, $value];
				}
			}
		}
		return null;
	}
}
