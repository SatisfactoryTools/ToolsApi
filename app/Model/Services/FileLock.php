<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

use Nette\Utils\FileSystem;
use RuntimeException;

/** Exclusive flock() on {lockDir}/{name}.lock, held across processes. */
class FileLock
{

	public function __construct(
		private readonly string $lockDir,
	)
	{
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function synchronized(string $name, callable $callback): mixed
	{
		FileSystem::createDir($this->lockDir, 0o775);

		// Lock files are never unlinked; removing one while another process holds or waits on it reintroduces the race.
		$handle = @fopen($this->lockDir . '/' . $name . '.lock', 'c'); // @ intentional
		if ($handle === false || !flock($handle, LOCK_EX)) {
			throw new RuntimeException(sprintf('Could not acquire lock: %s', $name));
		}

		try {
			return $callback();
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

}
