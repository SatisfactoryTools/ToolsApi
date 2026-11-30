<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

/**
 * Content-addressed world files under www/data/world, shared by every version whose world matches:
 * `source-*.json` (extracted default world, the generator's input) and `collectibles-*.json` come from
 * the assets extractor, `nodes-*.json` (the generator's output for one seed + settings) are written here.
 */
class WorldFileStorage
{

	public const string DIR = 'data/world';

	private const int HASH_LENGTH = 16;

	private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	public function __construct(
		private readonly WwwFiles $files,
	)
	{
	}

	/**
	 * @param array<string, mixed> $nodes
	 * @return string path relative to the www dir
	 */
	public function storeNodes(array $nodes): string
	{
		$json = json_encode($nodes, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
		$relativePath = sprintf('%s/nodes-%s.json', self::DIR, substr(hash('sha256', $json), 0, self::HASH_LENGTH));
		if (!is_file($this->files->path($relativePath))) {
			$this->files->writeAtomic($relativePath, $json);
		}

		return $relativePath;
	}

	/**
	 * The generator input for a data file's `worldSource` reference, or null when the reference is missing or
	 * does not name an existing source file (the generator then falls back to its configured default world).
	 */
	public function sourceFile(mixed $relativePath): ?string
	{
		if (!is_string($relativePath) || preg_match('~^' . preg_quote(self::DIR, '~') . '/source-[0-9a-f]+\.json$~', $relativePath) !== 1) {
			return null;
		}

		$absolute = $this->files->path($relativePath);

		return is_file($absolute) ? $absolute : null;
	}

}
