<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\MapPhoto;

use GdImage;
use RuntimeException;

/**
 * Turns FICSIT Atlas PMTiles archives (one zoom level each, AVIF tiles on a power-of-two grid in world
 * centimetres) into a static tile set under www/data/maps/<id>/: tiles/{z}/{x}/{y}.avif plus photo.json.
 * Levels above the shallowest archive are built by halving it down to one tile.
 */
class MapPhotoBuilder
{

	private const int TILE_TYPE_AVIF = 5;

	private const int OVERVIEW_QUALITY = 70;

	private const int OVERVIEW_SPEED = 8;

	public function __construct(
		private readonly string $wwwDir,
	)
	{
	}

	/**
	 * @param list<string> $sources archive paths or URLs
	 * @param callable(string $message): void $log
	 * @return string the new photo id
	 */
	public function build(array $sources, callable $log): string
	{
		$work = $this->mapsDir() . '/.photo-' . bin2hex(random_bytes(6));
		if (!@mkdir($work . '/tiles', 0o775, true)) { // @ intentional
			throw new RuntimeException(sprintf('Could not create %s.', $work));
		}

		try {
			$grid = null;
			$levels = [];
			$fingerprints = [];
			foreach ($sources as $source) {
				$log(sprintf('Reading %s', $source));
				$reader = new PmTilesReader($source);
				$header = $reader->header();
				if ($header['tileType'] !== self::TILE_TYPE_AVIF || $header['tileCompression'] !== 1) {
					throw new RuntimeException(sprintf('%s does not hold plain AVIF tiles.', $source));
				}
				$sourceGrid = $this->grid($reader->metadata(), $source);
				if ($grid !== null && ($grid['origin'] !== $sourceGrid['origin'] || $grid['cmPerPixel'] !== $sourceGrid['cmPerPixel'] || $grid['tileSize'] !== $sourceGrid['tileSize'])) {
					throw new RuntimeException(sprintf('%s uses another tile grid than the archives before it.', $source));
				}
				$grid ??= $sourceGrid;
				$fingerprints[] = $reader->fingerprint();

				$count = 0;
				$reader->eachTile(function (int $z, int $x, int $y, string $data) use ($work, &$count, $log): void {
					$this->writeFile($this->tilePath($work, $z, $x, $y), $data);
					if (++$count % 5000 === 0) {
						$log(sprintf('  %d tiles', $count));
					}
				});
				$log(sprintf('  %d tiles, zoom %d-%d', $count, $header['minZoom'], $header['maxZoom']));
				for ($z = $header['minZoom']; $z <= $header['maxZoom']; $z++) {
					$levels[$z] = true;
				}
			}
			if ($grid === null) {
				throw new RuntimeException('No archives given.');
			}

			$minLevel = min(array_keys($levels));
			$maxLevel = max(array_keys($levels));
			for ($z = $minLevel - 1; $z >= 0; $z--) {
				$built = $this->buildOverviewLevel($work, $z, $grid['tileSize']);
				$log(sprintf('Built %d overview tiles at zoom %d', $built, $z));
			}

			sort($fingerprints);
			$id = substr(hash('sha256', implode("\n", $fingerprints)), 0, 16);
			$this->writeFile($work . '/photo.json', json_encode([
				'id' => $id,
				'format' => 'avif',
				'tileSize' => $grid['tileSize'],
				'minZoom' => 0,
				'maxZoom' => $maxLevel,
				'originX' => $grid['origin'][0],
				'originY' => $grid['origin'][1],
				'cmPerPixel' => $grid['cmPerPixel'],
				'world' => $grid['border'],
				'description' => $grid['description'],
				'credit' => 'FICSIT Atlas',
				'creditUrl' => 'https://ficsit-atlas.com/',
			], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

			$target = $this->mapsDir() . '/' . $id;
			if (is_dir($target)) {
				throw new RuntimeException(sprintf('Photo %s already exists; nothing was replaced.', $id));
			}
			if (!@rename($work, $target)) { // @ intentional
				throw new RuntimeException(sprintf('Could not move the tiles to %s.', $target));
			}
			return $id;
		} catch (\Throwable $e) {
			$log(sprintf('Failed; the partial tiles stay in %s', $work));
			throw $e;
		}
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @return array{origin: array{float, float}, cmPerPixel: float, tileSize: int, border: array{minX: float, minY: float, maxX: float, maxY: float}, description: string}
	 */
	private function grid(array $metadata, string $source): array
	{
		$grid = $metadata['grid'] ?? null;
		$origin = $grid['grid_origin_cm'] ?? null;
		$border = $grid['border_cm'] ?? null;
		if (!is_array($origin) || count($origin) !== 2 || !is_array($border) || count($border) !== 4
			|| !is_numeric($grid['cm_per_px_z0'] ?? null) || !is_int($grid['tile_px'] ?? null)) {
			throw new RuntimeException(sprintf('%s has no FICSIT Atlas grid in its metadata.', $source));
		}
		return [
			'origin' => [(float) $origin[0], (float) $origin[1]],
			'cmPerPixel' => (float) $grid['cm_per_px_z0'],
			'tileSize' => $grid['tile_px'],
			'border' => ['minX' => (float) $border[0], 'minY' => (float) $border[1], 'maxX' => (float) $border[2], 'maxY' => (float) $border[3]],
			'description' => is_string($metadata['description'] ?? null) ? $metadata['description'] : '',
		];
	}

	private function buildOverviewLevel(string $work, int $z, int $tileSize): int
	{
		$parents = [];
		foreach (glob($work . '/tiles/' . ($z + 1) . '/*/*.avif') ?: [] as $child) {
			$x = (int) basename(dirname($child));
			$y = (int) basename($child, '.avif');
			$parents[($x >> 1) . '/' . ($y >> 1)] = [$x >> 1, $y >> 1];
		}

		foreach ($parents as [$x, $y]) {
			$canvas = $this->blank($tileSize * 2);
			for ($dy = 0; $dy < 2; $dy++) {
				for ($dx = 0; $dx < 2; $dx++) {
					$path = $this->tilePath($work, $z + 1, 2 * $x + $dx, 2 * $y + $dy);
					if (!is_file($path)) {
						continue;
					}
					$child = @imagecreatefromavif($path); // @ intentional
					if ($child === false) {
						throw new RuntimeException(sprintf('Could not decode %s.', $path));
					}
					imagecopy($canvas, $child, $dx * $tileSize, $dy * $tileSize, 0, 0, $tileSize, $tileSize);
				}
			}
			$tile = $this->blank($tileSize);
			imagecopyresampled($tile, $canvas, 0, 0, 0, 0, $tileSize, $tileSize, $tileSize * 2, $tileSize * 2);

			$path = $this->tilePath($work, $z, $x, $y);
			$this->ensureDir(dirname($path));
			if (!imageavif($tile, $path, self::OVERVIEW_QUALITY, self::OVERVIEW_SPEED)) {
				throw new RuntimeException(sprintf('Could not encode %s.', $path));
			}
		}
		return count($parents);
	}

	private function blank(int $size): GdImage
	{
		$image = imagecreatetruecolor($size, $size);
		imagealphablending($image, false);
		imagesavealpha($image, true);
		imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
		imagealphablending($image, true);
		return $image;
	}

	private function writeFile(string $path, string $data): void
	{
		$this->ensureDir(dirname($path));
		if (@file_put_contents($path, $data) === false) { // @ intentional
			throw new RuntimeException(sprintf('Could not write %s.', $path));
		}
	}

	private function ensureDir(string $dir): void
	{
		if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) { // @ intentional
			throw new RuntimeException(sprintf('Could not create %s.', $dir));
		}
	}

	private function tilePath(string $root, int $z, int $x, int $y): string
	{
		return sprintf('%s/tiles/%d/%d/%d.avif', $root, $z, $x, $y);
	}

	private function mapsDir(): string
	{
		return rtrim($this->wwwDir, '/') . '/data/maps';
	}

}
