<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\OAuth;

use greeny\SatisfactoryTools\Api\Model\Services\Http\HttpClient;
use greeny\SatisfactoryTools\Api\Model\Services\Http\HttpTransportException;
use JsonException;
use Psr\Log\LoggerInterface;

abstract class AbstractOAuthProvider implements OAuthProviderInterface
{

	private const int Timeout = 15;

	private ?LoggerInterface $logger = null;

	public function __construct(
		private readonly HttpClient $http,
	)
	{
	}

	public function setLogger(LoggerInterface $logger): void
	{
		$this->logger = $logger;
	}

	/**
	 * @param array<string, string> $form
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	protected function postForm(string $url, array $form, array $headers = []): array
	{
		$headers['Content-Type'] = 'application/x-www-form-urlencoded';

		return $this->request('POST', $url, http_build_query($form), $headers);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	protected function getJson(string $url, array $headers = []): array
	{
		return $this->request('GET', $url, null, $headers);
	}

	/** @param array<string, string> $form */
	protected function postFormRaw(string $url, array $form): string
	{
		return $this->rawRequest('POST', $url, http_build_query($form), [
			'Content-Type' => 'application/x-www-form-urlencoded',
		]);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	private function request(string $method, string $url, ?string $body, array $headers): array
	{
		$raw = $this->rawRequest($method, $url, $body, $headers + ['Accept' => 'application/json']);

		try {
			$decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new OAuthException('Provider ' . $this->getKey() . ' returned a non-JSON response');
		}

		if (!is_array($decoded)) {
			throw new OAuthException('Provider ' . $this->getKey() . ' returned an unexpected response');
		}

		/** @var array<string, mixed> $decoded */
		return $decoded;
	}

	/** @param array<string, string> $headers */
	private function rawRequest(string $method, string $url, ?string $body, array $headers): string
	{
		// The details go to the log only: they describe our server's network, not anything the user can act on.
		try {
			$response = $this->http->send($method, $url, $body, $headers, self::Timeout);
		} catch (HttpTransportException $e) {
			$this->logger?->warning(sprintf('Could not reach provider %s: %s', $this->getKey(), $e->reason));
			throw new OAuthException('Could not reach ' . ucfirst($this->getKey()) . '. Please try again later.');
		}

		if ($response->status >= 400) {
			$this->logger?->warning(sprintf('Provider %s answered HTTP %d for %s: %s', $this->getKey(), $response->status, strtok($url, '?'), mb_substr($response->body, 0, 500)));
			throw new OAuthException(ucfirst($this->getKey()) . ' refused the sign-in. Please try again.');
		}

		return $response->body;
	}

}
