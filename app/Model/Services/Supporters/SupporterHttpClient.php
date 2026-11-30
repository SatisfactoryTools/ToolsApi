<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Supporters;

use greeny\SatisfactoryTools\Api\Model\Services\Http\HttpClient;
use greeny\SatisfactoryTools\Api\Model\Services\Http\HttpTransportException;

/** JSON calls of the supporter sources (Patreon, PayPal, Discord), failing with SupporterSyncException. */
class SupporterHttpClient
{

	private const int Timeout = 30;

	public function __construct(
		private readonly HttpClient $http,
	)
	{
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, body: array<string, mixed>|null}
	 */
	public function request(string $method, string $url, ?string $body = null, array $headers = []): array
	{
		try {
			$response = $this->http->send($method, $url, $body, ['Accept' => 'application/json'] + $headers, self::Timeout);
		} catch (HttpTransportException $e) {
			throw new SupporterSyncException($e->getMessage(), 0, $e);
		}

		return ['status' => $response->status, 'body' => $response->json()];
	}

}
