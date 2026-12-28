<?php

declare(strict_types=1);

namespace OCA\DigikamSync\Metadata;

/** digiKam falls back to IPTC keywords, so a removed tag must not survive there. */
final class Iptc {
	private const HEADER = "Photoshop 3.0\0";

	/**
	 * @param string $data payload of an APP13 segment
	 * @param list<string> $keywords
	 * @return string the payload, unchanged if it holds none of the keywords or cannot be parsed
	 */
	public static function removeKeywords(string $data, array $keywords): string {
		if (!str_starts_with($data, self::HEADER)) {
			return $data;
		}
		// IPTC limits keywords to 64 bytes
		$keywords = array_map(static fn (string $k): string => mb_strtolower(mb_strcut($k, 0, 64)), $keywords);
		$out = self::HEADER;
		$pos = strlen(self::HEADER);
		$changed = false;
		while ($pos + 12 <= strlen($data)) {
			if (substr($data, $pos, 4) !== '8BIM') {
				return $data;
			}
			$nameLength = ord($data[$pos + 6]) + 1;
			$sizeAt = $pos + 6 + $nameLength + $nameLength % 2;
			if ($sizeAt + 4 > strlen($data)) {
				return $data;
			}
			$size = unpack('N', $data, $sizeAt)[1];
			$end = $sizeAt + 4 + $size;
			if ($end > strlen($data)) {
				return $data;
			}
			if (substr($data, $pos + 4, 2) === "\x04\x04") {
				$iptc = self::filter(substr($data, $sizeAt + 4, $size), $keywords);
				if ($iptc !== null) {
					$changed = true;
					$out .= substr($data, $pos, $sizeAt - $pos) . pack('N', strlen($iptc)) . $iptc . (strlen($iptc) % 2 ? "\0" : '');
					$pos = $end + $size % 2;
					continue;
				}
			}
			$out .= substr($data, $pos, $end + $size % 2 - $pos);
			$pos = $end + $size % 2;
		}
		return $changed ? $out . substr($data, $pos) : $data;
	}

	/**
	 * @param list<string> $keywords
	 * @return string|null null if nothing has to change
	 */
	private static function filter(string $iptc, array $keywords): ?string {
		$out = '';
		$pos = 0;
		$changed = false;
		while ($pos + 5 <= strlen($iptc) && $iptc[$pos] === "\x1C") {
			$length = unpack('n', $iptc, $pos + 3)[1];
			if ($length >= 0x8000 || $pos + 5 + $length > strlen($iptc)) {
				return null;
			}
			$value = substr($iptc, $pos + 5, $length);
			if (substr($iptc, $pos + 1, 2) === "\x02\x19" && in_array(mb_strtolower($value), $keywords, true)) {
				$changed = true;
			} else {
				$out .= substr($iptc, $pos, 5 + $length);
			}
			$pos += 5 + $length;
		}
		return $changed ? $out . substr($iptc, $pos) : null;
	}
}
