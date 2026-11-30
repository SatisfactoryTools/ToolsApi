<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Http;

use RuntimeException;

/** No HTTP response at all: DNS, connection, TLS or timeout. */
class HttpTransportException extends RuntimeException
{

	public function __construct(
		public readonly string $host,
		public readonly string $reason,
	)
	{
		parent::__construct('Could not reach ' . $host . ': ' . $reason);
	}

}
