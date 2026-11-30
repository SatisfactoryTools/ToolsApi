<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Legacy;

use greeny\SatisfactoryTools\Api\Model\Services\Process\ProcessException;
use greeny\SatisfactoryTools\Api\Model\Services\Process\ProcessRunner;
use greeny\SatisfactoryTools\Api\Model\Services\Process\ProcessTimeoutException;
use Nette\Utils\Strings;

class LPSolver
{

	public function __construct(
		private readonly ProcessRunner $processRunner,
		private readonly string $lpSolveBin = '/usr/bin/lp_solve',
		private readonly int $timeout = 30,
	)
	{
	}

	/** @return array{variables: array<string, string>, recipes: array<string, string>}|null */
	public function call(string $request): ?array
	{
		try {
			$result = $this->processRunner->run([$this->lpSolveBin, '-s3', '-S3'], $request, $this->timeout);
		} catch (ProcessTimeoutException) {
			throw new LegacySolverException('lp_solve timed out after ' . $this->timeout . 's', timeout: true);
		} catch (ProcessException) {
			throw new LegacySolverException('lp_solve not found');
		}

		if ($result->stderr) {
			throw new LegacySolverException($result->stderr);
		}
		return $this->parseResult($result->stdout);
	}

	/** @return array{variables: array<string, string>, recipes: array<string, string>}|null */
	private function parseResult(string $result): ?array
	{
		$parts = explode('Actual values of the constraints:', $result, 2);
		if (count($parts) !== 2) {
			return null;
		}

		$recipes = [];
		foreach (Strings::matchAll($parts[0], '/([a-zA-Z0-9\_@#]+)\s+(-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+\-]?\d+)?)/') as $match) {
			if ((float) $match[2] !== 0.0 && !in_array($match[1], ['min', 'max'], true)) {
				$recipes[$match[1]] = $match[2];
			}
		}

		$variables = [];
		foreach (Strings::matchAll($parts[1], '/([a-zA-Z0-9\_@#]+)\s+(-?\d+\.?\d*)/') as $match) {
			if ((float) $match[2] !== 0.0 && !in_array($match[1], ['min', 'max'], true)) {
				$variables[$match[1]] = $match[2];
			}
		}

		return [
			'variables' => $this->fixRepeating($variables),
			'recipes' => $this->fixRepeating($recipes),
		];
	}

	/**
	 * @param array<string, string> $numbers
	 * @return array<string, string>
	 */
	private function fixRepeating(array $numbers): array
	{
		$searches = [
			'111' => str_repeat('1', 10),
			'222' => str_repeat('2', 10),
			'333' => str_repeat('3', 10),
			'444' => str_repeat('4', 10),
			'556' => str_repeat('5', 10),
			'667' => str_repeat('6', 10),
			'778' => str_repeat('7', 10),
			'889' => str_repeat('8', 10),
		];

		return array_map(function (string $number) use ($searches): string {
			if (strpos($number, '.') === false) {
				return $number;
			}
			[$whole, $decimal] = explode('.', $number, 2);
			if (strlen($decimal) < 3) {
				return $number;
			}

			foreach ($searches as $repeating => $replace) {
				if (substr($decimal, -3) === (string) $repeating) {
					$decimal = substr($decimal, 0, -3) . $replace;
					break;
				}
			}
			return implode('.', [$whole, $decimal]);
		}, $numbers);
	}

}
