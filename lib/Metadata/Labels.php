<?php

declare(strict_types=1);

namespace OCA\FileMetadata\Metadata;

/** Rating, and the colour and pick label that digiKam adds. 0 means not set. */
final class Labels {
	public const RATING = 'rating';
	public const COLOR = 'color';
	public const PICK = 'pick';

	/** Highest value of each kind */
	public const MAX = [self::RATING => 5, self::COLOR => 9, self::PICK => 3];

	public static function isValid(string $kind, int $value): bool {
		return isset(self::MAX[$kind]) && $value >= 0 && $value <= self::MAX[$kind];
	}
}
