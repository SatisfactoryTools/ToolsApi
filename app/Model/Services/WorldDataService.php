<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

use greeny\SatisfactoryTools\Api\Model\Services\Process\ProcessException;
use greeny\SatisfactoryTools\Api\Model\Services\Process\ProcessRunner;
use greeny\SatisfactoryTools\Api\Model\Services\Process\ProcessTimeoutException;
use JsonException;
use Nette\Caching\Cache;
use Nette\Caching\Storage;
use RuntimeException;
use Throwable;

class WorldDataService
{

	public const array MODES = ['none', 'random', 'basic-rich', 'advanced-rich', 'fossil-fuel-rich'];

	public const array PURITY_SETTINGS = ['no-change', 'all-impure', 'decrease', 'all-normal', 'increase', 'all-pure', 'all-random'];

	public const string DEFAULT_MODE = 'none';

	public const string DEFAULT_PURITY = 'no-change';

	private const array PURITIES = ['impure', 'normal', 'pure'];

	private const string CACHE_LIFETIME = '7 days';

	private readonly Cache $cache;

	public function __construct(
		private readonly ProcessRunner $processRunner,
		private readonly string $generatorBin,
		private readonly string $worldFile,
		Storage $storage,
		private readonly FileLock $lock,
		private readonly int $timeout = 60,
	)
	{
		$this->cache = new Cache($storage, 'world-data');
	}

	/**
	 * Per-resource node counts by purity for one seed + settings.
	 * @param (callable(): void)|null $beforeRun called only when the binary actually has to run, so a caller can rate-limit just that
	 * @param string|null $worldFile generator input (an extracted world source); null = the configured default world
	 * @return array<string, mixed>
	 */
	public function generate(int $seed, string $mode = self::DEFAULT_MODE, string $purity = self::DEFAULT_PURITY, ?callable $beforeRun = null, ?string $worldFile = null): array
	{
		return $this->aggregate($this->generateNodes($seed, $mode, $purity, $beforeRun, $worldFile), $seed, $mode, $purity);
	}

	/**
	 * The generator's raw output: every node with its name, resource, purity and location.
	 * @param (callable(): void)|null $beforeRun called only when the binary actually has to run
	 * @return array<string, mixed>
	 */
	public function generateNodes(int $seed, string $mode = self::DEFAULT_MODE, string $purity = self::DEFAULT_PURITY, ?callable $beforeRun = null, ?string $worldFile = null): array
	{
		if (!in_array($mode, self::MODES, true)) {
			throw new WorldDataException('Unknown mode: ' . $mode);
		}
		if (!in_array($purity, self::PURITY_SETTINGS, true)) {
			throw new WorldDataException('Unknown purity setting: ' . $purity);
		}
		$worldFile ??= $this->worldFile;
		if ($this->generatorBin === '' || $worldFile === '') {
			throw new WorldDataException('World data generator is not configured');
		}
		if (!is_file($this->generatorBin) || !is_executable($this->generatorBin)) {
			throw new WorldDataException('World data generator binary is missing or not executable');
		}
		$worldHash = @hash_file('sha256', $worldFile); // @ intentional
		if ($worldHash === false) {
			throw new WorldDataException('World data file not found');
		}

		$key = [$mode, $purity, $seed, substr($worldHash, 0, 12)];
		$cached = $this->readCache($key);
		if ($cached !== null) {
			return $cached;
		}

		if ($beforeRun !== null) {
			$beforeRun();
		}

		$generate = fn (): array => $this->generateUncached($seed, $mode, $purity, $worldFile);

		// The endpoint is anonymous, so the lock keeps a thundering herd from running the expensive binary in parallel.
		// Keys share 256 lock files (two hex digits of their hash): lock files are never removed, so one per seed would pile up.
		$started = false;
		try {
			return $this->lock->synchronized(
				'world-data-' . substr(md5(serialize($key)), 0, 2),
				function () use ($key, $generate, &$started): array {
					$started = true;
					// Another request may have produced the result while we waited for the lock.
					$cached = $this->readCache($key);
					if ($cached !== null) {
						return $cached;
					}

					$result = $generate();
					$this->writeCache($key, $result);

					return $result;
				},
			);
		} catch (RuntimeException $e) {
			if ($started) {
				throw $e;
			}

			return $generate(); // no lock - run unguarded rather than fail
		}
	}

	/**
	 * @param list<int|string> $key
	 * @return array<string, mixed>|null
	 */
	private function readCache(array $key): ?array
	{
		try {
			$cached = @$this->cache->load($key); // @ intentional - a broken entry is a miss
		} catch (Throwable) {
			return null;
		}

		return is_array($cached) ? $cached : null;
	}

	/**
	 * Caching is best-effort: a failure in temp/ must never fail the request, the result is still returned.
	 * @param list<int|string> $key
	 * @param array<string, mixed> $result
	 */
	private function writeCache(array $key, array $result): void
	{
		try {
			@$this->cache->save($key, $result, [Cache::Expire => self::CACHE_LIFETIME]); // @ intentional
		} catch (Throwable) {
		}
	}

	/** @return array<string, mixed> */
	private function generateUncached(int $seed, string $mode, string $purity, string $worldFile): array
	{
		return $this->run([
			$this->generatorBin,
			'--seed=' . $seed,
			'--mode=' . $mode,
			'--purity=' . $purity,
			'--world-file=' . $worldFile,
		]);
	}

	/**
	 * @param list<string> $command
	 * @return array<string, mixed>
	 */
	private function run(array $command): array
	{
		try {
			$result = $this->processRunner->run($command, null, $this->timeout);
		} catch (ProcessTimeoutException) {
			throw new WorldDataException('World data generator timed out after ' . $this->timeout . 's');
		} catch (ProcessException) {
			throw new WorldDataException('Could not start the world data generator');
		}

		if ($result->exitCode !== 0) {
			$detail = trim($result->stderr);
			throw new WorldDataException(
				'World data generator failed (exit ' . $result->exitCode . ')' . ($detail !== '' ? ': ' . $detail : ''),
			);
		}

		try {
			$decoded = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new WorldDataException('World data generator returned invalid JSON', 0, $e);
		}

		if (!is_array($decoded)) {
			throw new WorldDataException('World data generator returned an unexpected response');
		}

		/** @var array<string, mixed> $decoded */
		return $decoded;
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>
	 */
	public function aggregate(array $raw, int $seed, string $mode, string $purity): array
	{
		$resourceNodes = [];
		foreach ($this->list($raw, 'resourceNodes') as $node) {
			$resource = (string) ($node['resource'] ?? '');
			$nodePurity = (string) ($node['purity'] ?? '');
			if ($resource === '' || $nodePurity === '') {
				continue;
			}
			$resourceNodes[$resource][$nodePurity] = ($resourceNodes[$resource][$nodePurity] ?? 0) + 1;
		}

		$geysers = [];
		foreach ($this->list($raw, 'geysers') as $geyser) {
			$nodePurity = (string) ($geyser['purity'] ?? '');
			if ($nodePurity !== '') {
				$geysers[$nodePurity] = ($geysers[$nodePurity] ?? 0) + 1;
			}
		}

		$fracking = [];
		foreach ($this->list($raw, 'frackingCores') as $core) {
			$resource = (string) ($core['resource'] ?? '');
			if ($resource === '') {
				continue;
			}
			$fracking[$resource]['cores'] = ($fracking[$resource]['cores'] ?? 0) + 1;
			foreach ($this->list($core, 'satellites') as $satellite) {
				$nodePurity = (string) ($satellite['purity'] ?? '');
				if ($nodePurity !== '') {
					$fracking[$resource]['satellites'][$nodePurity] = ($fracking[$resource]['satellites'][$nodePurity] ?? 0) + 1;
				}
			}
		}

		return [
			'gameVersion' => isset($raw['gameVersion']) ? (string) $raw['gameVersion'] : null,
			'seed' => $seed,
			'mode' => $mode,
			'purity' => $purity,
			'resourceNodes' => array_map(fn (array $c): array => $this->withPurities($c), $resourceNodes),
			'geysers' => $this->withPurities($geysers),
			'frackingCores' => array_map(
				fn (array $c): array => [
					'cores' => $c['cores'] ?? 0,
					'satellites' => $this->withPurities($c['satellites'] ?? []),
				],
				$fracking,
			),
		];
	}

	/**
	 * @param array<string, int> $counts
	 * @return array<string, int>
	 */
	private function withPurities(array $counts): array
	{
		$result = [];
		foreach (self::PURITIES as $purity) {
			$result[$purity] = $counts[$purity] ?? 0;
		}
		return $result;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return list<array<string, mixed>>
	 */
	private function list(array $data, string $key): array
	{
		$value = $data[$key] ?? [];
		if (!is_array($value)) {
			return [];
		}
		return array_values(array_filter($value, 'is_array'));
	}

}
