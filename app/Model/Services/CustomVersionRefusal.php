<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

use Nette\Http\IResponse;
use RuntimeException;

class CustomVersionRefusal extends RuntimeException
{

	/** @param array<string, mixed> $extra more keys for the error body */
	public function __construct(
		string $message,
		public readonly int $status = IResponse::S400_BadRequest,
		public readonly array $extra = [],
		public readonly ?int $retryAfter = null,
	)
	{
		parent::__construct($message);
	}

}
