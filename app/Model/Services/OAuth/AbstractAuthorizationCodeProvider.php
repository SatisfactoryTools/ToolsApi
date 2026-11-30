<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\OAuth;

use greeny\SatisfactoryTools\Api\Model\Services\Http\HttpClient;

/** OAuth 2.0 authorization code flow: redirect with client_id + redirect_uri, then trade the code for an access token. */
abstract class AbstractAuthorizationCodeProvider extends AbstractOAuthProvider
{

	public function __construct(
		private readonly string $clientId,
		private readonly string $clientSecret,
		HttpClient $http,
	)
	{
		parent::__construct($http);
	}

	/** In user-facing messages, e.g. "GitHub did not return an access token". */
	abstract protected function displayName(): string;

	abstract protected function authorizeUrl(): string;

	abstract protected function tokenUrl(): string;

	/** @return array<string, string> query parameters after client_id and redirect_uri, including the state */
	abstract protected function authorizeParams(string $state): array;

	final public function getAuthorizationUrl(string $state, string $redirectUri): string
	{
		return $this->authorizeUrl() . '?' . http_build_query([
			'client_id' => $this->clientId,
			'redirect_uri' => $redirectUri,
		] + $this->authorizeParams($state));
	}

	/**
	 * @param array<string, mixed> $params the callback parameters
	 * @param array<string, string> $extraTokenForm sent between client_secret and code
	 * @return string the access token
	 */
	protected function exchangeCode(array $params, string $redirectUri, array $extraTokenForm = []): string
	{
		$code = is_scalar($params['code'] ?? null) ? (string) $params['code'] : '';
		if ($code === '') {
			throw new OAuthException($this->displayName() . ' did not return an authorization code');
		}

		$token = $this->postForm($this->tokenUrl(), [
			'client_id' => $this->clientId,
			'client_secret' => $this->clientSecret,
		] + $extraTokenForm + [
			'code' => $code,
			'redirect_uri' => $redirectUri,
		]);

		$accessToken = (string) ($token['access_token'] ?? '');
		if ($accessToken === '') {
			throw new OAuthException($this->displayName() . ' did not return an access token');
		}

		return $accessToken;
	}

}
