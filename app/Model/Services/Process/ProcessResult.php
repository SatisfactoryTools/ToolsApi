<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Process;

class ProcessResult
{

	public function __construct(
		public readonly int $exitCode,
		public readonly string $stdout,
		public readonly string $stderr,
	)
	{
	}

}
