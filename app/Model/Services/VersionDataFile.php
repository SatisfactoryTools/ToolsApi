<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

use greeny\SatisfactoryTools\Api\Model\Entities\Version;
use RuntimeException;

/** Reads and atomically rewrites official version data files (paths relative to the www dir). */
class VersionDataFile
{

	/** Data-file metadata keys that point at the version's world: map tiles, photo map tiles, extracted world + collectibles, positioned nodes. */
	public const array WORLD_REFERENCE_KEYS = ['map', 'mapPhoto', 'worldSource', 'collectibles', 'worldNodes'];

	/** Matches the extractor's formatting. */
	private const int JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	public function __construct(
		private readonly WwwFiles $files,
	)
	{
	}

	/**
	 * @return array<string, mixed>
	 * @throws RuntimeException
	 */
	public function read(string $relativePath): array
	{
		return $this->files->readJson($relativePath);
	}

	/**
	 * @param array<string, mixed> $data
	 * @throws RuntimeException
	 */
	public function write(string $relativePath, array $data): void
	{
		$this->files->writeJsonAtomic($relativePath, $data, self::JSON_FLAGS);
	}

	/**
	 * Merges $stamp into the metadata of every data file of the version (its current one and all its builds).
	 * @param array<string, mixed> $stamp
	 * @param (callable(string): void)|null $written called with each path once it is written
	 * @throws RuntimeException
	 */
	public function mergeMetadata(Version $version, array $stamp, ?callable $written = null): void
	{
		$paths = [$version->dataPath];
		foreach ($version->builds as $build) {
			$paths[] = $build->dataPath;
		}
		foreach (array_unique($paths) as $path) {
			$data = $this->read($path);
			$data['metadata'] = array_replace(is_array($data['metadata'] ?? null) ? $data['metadata'] : [], $stamp);
			$this->write($path, $data);
			if ($written !== null) {
				$written($path);
			}
		}
	}

}
