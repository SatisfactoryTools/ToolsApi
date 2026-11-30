<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

use Ramsey\Uuid\UuidInterface;
use stdClass;

class ModDataStorage
{

	/** Keyed by className; materials and resources are lists. */
	private const array KEYED_COLLECTIONS = ['items', 'recipes', 'buildings', 'schematics'];

	public function __construct(
		private readonly WwwFiles $files,
	)
	{
	}

	/** @param array<string, mixed> $data */
	public function store(UuidInterface $modVersionUuid, array $data): string
	{
		$relativePath = 'data/mods/' . $modVersionUuid->toString() . '.json';
		$this->files->writeJsonAtomic($relativePath, $this->restoreEmptyObjects($data), 0);

		return $relativePath;
	}

	public function delete(?string $relativePath): void
	{
		if ($relativePath === null) {
			return;
		}

		$absolute = $this->files->path($relativePath);
		if (is_file($absolute)) {
			@unlink($absolute); // @ intentional
		}
	}

	/**
	 * The body is decoded into PHP arrays, so an empty JSON object would be written back as [].
	 * @param array<string, mixed> $file
	 * @return array<string, mixed>
	 */
	private function restoreEmptyObjects(array $file): array
	{
		$wrapped = array_key_exists('data', $file) && is_array($file['data']);
		$data = $wrapped ? $file['data'] : $file;

		foreach (self::KEYED_COLLECTIONS as $collection) {
			if (($data[$collection] ?? null) === []) {
				$data[$collection] = new stdClass();
			}
		}

		if (!$wrapped) {
			return $data;
		}
		$file['data'] = $data === [] ? new stdClass() : $data;
		if (($file['metadata'] ?? null) === []) {
			$file['metadata'] = new stdClass();
		}

		return $file;
	}

}
