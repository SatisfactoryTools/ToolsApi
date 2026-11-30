<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

use JsonException;
use Nette\IOException;
use Nette\Utils\FileSystem;
use RuntimeException;

/** Files under the www dir, which Apache serves statically; paths are relative to it. */
class WwwFiles
{

	public function __construct(
		private readonly string $wwwDir,
	)
	{
	}

	public function path(string $relativePath): string
	{
		return rtrim($this->wwwDir, '/') . '/' . ltrim($relativePath, '/');
	}

	/**
	 * @return array<array-key, mixed>
	 * @throws RuntimeException when the file is missing, not valid JSON or not a JSON object/array
	 */
	public function readJson(string $relativePath): array
	{
		$absolute = $this->path($relativePath);
		try {
			$data = json_decode(FileSystem::read($absolute), true, flags: JSON_THROW_ON_ERROR);
		} catch (IOException $e) {
			throw new RuntimeException(sprintf('Could not read data file: %s', $absolute), 0, $e);
		} catch (JsonException $e) {
			throw new RuntimeException(sprintf('Data file is not valid JSON: %s', $absolute), 0, $e);
		}
		if (!is_array($data)) {
			throw new RuntimeException(sprintf('Data file is not a JSON object: %s', $absolute));
		}

		return $data;
	}

	/** @return array<array-key, mixed>|null null when the file is missing, unreadable, not valid JSON or not a JSON object/array */
	public function tryReadJson(string $relativePath): ?array
	{
		try {
			return $this->readJson($relativePath);
		} catch (RuntimeException) {
			return null;
		}
	}

	/** @throws RuntimeException */
	public function writeJsonAtomic(string $relativePath, mixed $data, int $jsonFlags): void
	{
		try {
			$json = json_encode($data, $jsonFlags | JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new RuntimeException(sprintf('Could not encode %s', $this->path($relativePath)), 0, $e);
		}

		$this->writeAtomic($relativePath, $json);
	}

	/** @throws IOException */
	public function writeAtomic(string $relativePath, string $contents): void
	{
		$absolute = $this->path($relativePath);
		$this->ensureDir(dirname($absolute));

		// Write-then-rename, so a reader never sees a half-written file. Not FileSystem::rename(): it deletes the target first.
		$tmp = $absolute . '.' . bin2hex(random_bytes(4)) . '.tmp';
		try {
			FileSystem::write($tmp, $contents, null);
		} catch (IOException $e) {
			@unlink($tmp); // @ intentional
			throw $e;
		}
		if (!@rename($tmp, $absolute)) { // @ intentional
			@unlink($tmp); // @ intentional
			throw new IOException(sprintf('Could not write %s', $absolute));
		}
	}

	/** @throws IOException */
	public function ensureDir(string $absoluteDir, int $mode = 0o775): void
	{
		FileSystem::createDir($absoluteDir, $mode);
	}

}
