<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Metadata;

/** Reads EXIF data, which has the structure of a TIFF file. Most RAW files start with it, too. */
final class Exif {
	private const MAKE = 0x010F;
	private const MODEL = 0x0110;
	private const JPEG_START = 0x0201;
	private const JPEG_LENGTH = 0x0202;
	private const ORIENTATION = 0x0112;
	private const EXIF_IFD = 0x8769;
	private const DATE_TIME_ORIGINAL = 0x9003;
	private const DATE_TIME_DIGITIZED = 0x9004;
	private const WIDTH = 0xA002;
	private const HEIGHT = 0xA003;
	private const LENS_MAKE = 0xA433;
	private const LENS_MODEL = 0xA434;
	/** Most cameras only store the model. These parts of it are only used by one maker. */
	private const LENS_MAKERS = [
		'Sigma' => '/\| (Art|Contemporary|Sports)\b|\bD[CG] (DN|HSM|OS)\b/',
		'Tamron' => '/\bDi (II|III)\b|\b[AB]\d{3}$/',
		'Sony' => '/^(E|FE) .*\b(OSS|GM|ZA)\b|^(E|FE) PZ /',
	];

	private readonly bool $little;

	/** @param string $tiff may be cut off, then later values are missing */
	public function __construct(
		private readonly string $tiff,
	) {
		$this->little = str_starts_with($tiff, 'II');
	}

	public function orientation(): int {
		$entry = $this->isTiff() ? $this->entries($this->long(4))[self::ORIENTATION] ?? null : null;
		$value = $entry === null ? 1 : $this->short($entry + 8);
		return $value >= 1 && $value <= 8 ? $value : 1;
	}

	/** When the photo was taken, see self::timestamp() */
	public function taken(): ?int {
		$entries = $this->details();
		foreach ([self::DATE_TIME_ORIGINAL, self::DATE_TIME_DIGITIZED] as $tag) {
			$date = self::timestamp((string)$this->text($entries, $tag));
			if ($date !== null) {
				return $date;
			}
		}
		return null;
	}

	/** @return list<string> the small JPEG pictures stored with the photo, the smallest first */
	public function images(): array {
		$result = [];
		$ifd = $this->isTiff() ? $this->long(4) : 0;
		// The first directory describes the photo, the second one its thumbnail
		for ($i = 0; $i < 2 && $ifd !== 0; $i++) {
			$entries = $this->entries($ifd);
			if (isset($entries[self::JPEG_START], $entries[self::JPEG_LENGTH])) {
				$length = $this->long($entries[self::JPEG_LENGTH] + 8);
				$jpeg = substr($this->tiff, $this->long($entries[self::JPEG_START] + 8), $length);
				if (strlen($jpeg) === $length && str_starts_with($jpeg, "\xFF\xD8")) {
					$result[] = $jpeg;
				}
			}
			$ifd = $this->long($ifd + 2 + 12 * $this->short($ifd));
		}
		usort($result, static fn (string $a, string $b): int => strlen($a) <=> strlen($b));
		return $result;
	}

	/** @return array{0: int, 1: int}|null width and height of the photo, before it is turned upright */
	public function size(): ?array {
		$entries = $this->details();
		$size = [];
		foreach ([self::WIDTH, self::HEIGHT] as $tag) {
			$at = $entries[$tag] ?? null;
			// Type 3 is a short number
			$size[] = $at === null ? 0 : ($this->short($at + 2) === 3 ? $this->short($at + 8) : $this->long($at + 8));
		}
		return $size[0] > 0 && $size[1] > 0 ? $size : null;
	}

	/** Maker and model of the camera */
	public function camera(): ?string {
		$entries = $this->isTiff() ? $this->entries($this->long(4)) : [];
		return self::cameraName($this->text($entries, self::MAKE), $this->text($entries, self::MODEL));
	}

	public function lens(): ?string {
		$entries = $this->details();
		return self::lensName($this->text($entries, self::LENS_MAKE), $this->text($entries, self::LENS_MODEL));
	}

	/** The maker and model of a lens, null if the model is unknown */
	public static function lensName(?string $make, ?string $model): ?string {
		if ($model === null) {
			return null;
		}
		foreach ($make === null ? self::LENS_MAKERS : [] as $name => $pattern) {
			if (preg_match($pattern, $model) === 1) {
				$make = $name;
				break;
			}
		}
		return self::cameraName($make, $model);
	}

	/** Most makers repeat their name in the model, such as "NIKON CORPORATION" and "NIKON D5200" */
	public static function cameraName(?string $make, ?string $model): ?string {
		if ($make === null || $model === null) {
			return $model ?? $make;
		}
		return stripos($model, explode(' ', $make)[0]) === 0 ? $model : "$make $model";
	}

	/**
	 * Cameras rarely store a time zone, so the local time is taken as UTC. That is good enough to sort by.
	 *
	 * @param string $date like "2024:05:31 12:30:00" or "2024-05-31T12:30:00+02:00"
	 * @return int|null null for dates that are missing, impossible or in the future
	 */
	public static function timestamp(string $date): ?int {
		if (!preg_match('/^(\d{4})[:-](\d\d)[:-](\d\d)(?:[ T](\d\d):(\d\d)(?::(\d\d))?)?/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			return null;
		}
		$time = gmmktime((int)($m[4] ?? 0), (int)($m[5] ?? 0), (int)($m[6] ?? 0), (int)$m[2], (int)$m[3], (int)$m[1]);
		// Up to a day ahead can be the time zone
		return $time === false || (int)$m[1] < 1800 || $time > time() + 86400 ? null : $time;
	}

	private function isTiff(): bool {
		return str_starts_with($this->tiff, 'II') || str_starts_with($this->tiff, 'MM');
	}

	/** @return array<int, int> the entries about how the photo was taken */
	private function details(): array {
		$pointer = $this->isTiff() ? $this->entries($this->long(4))[self::EXIF_IFD] ?? null : null;
		return $pointer === null ? [] : $this->entries($this->long($pointer + 8));
	}

	/** @param array<int, int> $entries */
	private function text(array $entries, int $tag): ?string {
		if (!isset($entries[$tag])) {
			return null;
		}
		$length = $this->long($entries[$tag] + 4);
		$at = $length > 4 ? $this->long($entries[$tag] + 8) : $entries[$tag] + 8;
		$text = trim(mb_scrub(explode("\0", substr($this->tiff, $at, min($length, 255)))[0], 'UTF-8'));
		// Some cameras write dashes for a lens they do not know
		return trim($text, '- ') === '' ? null : $text;
	}

	/** @return array<int, int> tag => position of its entry */
	private function entries(int $ifd): array {
		$result = [];
		for ($i = 0, $count = $this->short($ifd); $i < $count; $i++) {
			$entry = $ifd + 2 + 12 * $i;
			if ($entry + 12 > strlen($this->tiff)) {
				break;
			}
			$result[$this->short($entry)] ??= $entry;
		}
		return $result;
	}

	private function short(int $at): int {
		return strlen($this->tiff) >= $at + 2 ? unpack($this->little ? 'v' : 'n', $this->tiff, $at)[1] : 0;
	}

	private function long(int $at): int {
		return strlen($this->tiff) >= $at + 4 ? unpack($this->little ? 'V' : 'N', $this->tiff, $at)[1] : 0;
	}
}
