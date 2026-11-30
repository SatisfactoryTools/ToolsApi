<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Http;

use JsonException;

class HttpResponse
{

	public function __construct(
		public readonly int $status,
		public readonly string $body,
	)
	{
	}

	/** @return array<array-key, mixed>|null null when the body is empty, not JSON or a JSON scalar */
	public function json(): ?array
	{
		if ($this->body === '') {
			return null;
		}
		try {
			$decoded = json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}

}
