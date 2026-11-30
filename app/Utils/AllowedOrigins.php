<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Utils;

class AllowedOrigins
{

	/** @var list<string> */
	private readonly array $origins;

	/** Comma-separated; an empty list allows every origin, so local development and self-hosted instances work without configuration. */
	public function __construct(string $configured)
	{
		$origins = [];
		foreach (explode(',', $configured) as $entry) {
			// Scheme and host are case-insensitive and browsers send them lowercased, without a trailing slash.
			$origin = strtolower(rtrim(trim($entry), '/'));
			if ($origin !== '') {
				$origins[] = $origin;
			}
		}
		$this->origins = $origins;
	}

	public function allows(string $origin): bool
	{
		return $this->origins === [] || in_array($origin, $this->origins, true);
	}

}
