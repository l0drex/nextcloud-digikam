<?php

declare(strict_types=1);

namespace OCA\ProPhoto\Metadata;

/** Reads EXIF data, which has the structure of a TIFF file. Most RAW files start with it, too. */
final class Exif {
	private const ORIENTATION = 0x0112;
	private const EXIF_IFD = 0x8769;
	private const DATE_TIME_ORIGINAL = 0x9003;
	private const DATE_TIME_DIGITIZED = 0x9004;

	private readonly bool $little;

	/** @param string $tiff may be cut off, then later values are missing */
	public function __construct(
		private readonly string $tiff,
	) {
		$this->little = str_starts_with($tiff, 'II');
	}

	public function orientation(): int {
		$entry = $this->entries($this->long(4))[self::ORIENTATION] ?? null;
		$value = $entry === null ? 1 : $this->short($entry + 8);
		return $value >= 1 && $value <= 8 ? $value : 1;
	}

	/** When the photo was taken, see self::timestamp() */
	public function taken(): ?int {
		if (!str_starts_with($this->tiff, 'II') && !str_starts_with($this->tiff, 'MM')) {
			return null;
		}
		$pointer = $this->entries($this->long(4))[self::EXIF_IFD] ?? null;
		$entries = $pointer === null ? [] : $this->entries($this->long($pointer + 8));
		foreach ([self::DATE_TIME_ORIGINAL, self::DATE_TIME_DIGITIZED] as $tag) {
			$date = isset($entries[$tag]) ? self::timestamp(substr($this->tiff, $this->long($entries[$tag] + 8), 19)) : null;
			if ($date !== null) {
				return $date;
			}
		}
		return null;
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
