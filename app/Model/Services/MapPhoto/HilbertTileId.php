<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\MapPhoto;

/** PMTiles numbers tiles level by level, each level along a Hilbert curve. */
class HilbertTileId
{

	/** @return array{int, int, int} [z, x, y] */
	public static function toZxy(int $tileId): array
	{
		$z = 0;
		$levelStart = 0;
		while ($levelStart + (1 << (2 * $z)) <= $tileId) {
			$levelStart += 1 << (2 * $z);
			$z++;
		}

		$t = $tileId - $levelStart;
		$x = 0;
		$y = 0;
		for ($s = 1; $s < (1 << $z); $s *= 2) {
			$rx = 1 & intdiv($t, 2);
			$ry = 1 & ($t ^ $rx);
			if ($ry === 0) {
				if ($rx === 1) {
					$x = $s - 1 - $x;
					$y = $s - 1 - $y;
				}
				[$x, $y] = [$y, $x];
			}
			$x += $s * $rx;
			$y += $s * $ry;
			$t = intdiv($t, 4);
		}
		return [$z, $x, $y];
	}

}
