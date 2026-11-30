<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Process;

class ProcessRunner
{

	/**
	 * No shell, so arguments cannot be injected. Without $stdin the child inherits ours.
	 * @param list<string> $command
	 * @throws ProcessException when the process cannot be started
	 * @throws ProcessTimeoutException when it runs longer than $timeout seconds (it is killed)
	 */
	public function run(array $command, ?string $stdin, int $timeout): ProcessResult
	{
		$descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
		if ($stdin !== null) {
			$descriptors[0] = ['pipe', 'r'];
		}

		$process = @proc_open($command, $descriptors, $pipes); // @ intentional
		if (!is_resource($process)) {
			throw new ProcessException('Could not start ' . $command[0]);
		}

		if ($stdin !== null) {
			fwrite($pipes[0], $stdin);
			fclose($pipes[0]);
		}

		// Both pipes are read together so a full pipe buffer cannot deadlock the child.
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);

		$output = [1 => '', 2 => ''];
		$deadline = microtime(true) + $timeout;

		while (true) {
			$status = proc_get_status($process);

			$read = [$pipes[1], $pipes[2]];
			$write = null;
			$except = null;
			if (@stream_select($read, $write, $except, 0, 200_000) > 0) { // @ intentional
				foreach ($read as $stream) {
					$chunk = fread($stream, 8192);
					if ($chunk === false || $chunk === '') {
						continue;
					}
					$output[$stream === $pipes[1] ? 1 : 2] .= $chunk;
				}
			}

			if (!$status['running']) {
				$exitCode = $status['exitcode'];
				break;
			}

			if (microtime(true) >= $deadline) {
				proc_terminate($process, 9);
				fclose($pipes[1]);
				fclose($pipes[2]);
				proc_close($process);
				throw new ProcessTimeoutException($command[0] . ' timed out after ' . $timeout . 's');
			}
		}

		foreach ([1, 2] as $i) {
			while (($chunk = fread($pipes[$i], 8192)) !== false && $chunk !== '') {
				$output[$i] .= $chunk;
			}
			fclose($pipes[$i]);
		}
		proc_close($process);

		return new ProcessResult($exitCode, $output[1], $output[2]);
	}

}
