<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\OAuth;

class GoogleProvider extends AbstractAuthorizationCodeProvider
{

	private const AuthorizeUrl = 'https://accounts.google.com/o/oauth2/v2/auth';
	private const TokenUrl = 'https://oauth2.googleapis.com/token';
	private const UserInfoUrl = 'https://openidconnect.googleapis.com/v1/userinfo';

	public function getKey(): string
	{
		return 'google';
	}

	public function fetchUserInfo(array $params, string $redirectUri): OAuthUserInfo
	{
		$accessToken = $this->exchangeCode($params, $redirectUri, ['grant_type' => 'authorization_code']);

		$user = $this->getJson(self::UserInfoUrl, ['Authorization' => 'Bearer ' . $accessToken]);

		$id = isset($user['sub']) ? (string) $user['sub'] : '';
		if ($id === '') {
			throw new OAuthException('Google did not return an account id');
		}

		$email = null;
		$verified = $user['email_verified'] ?? false;
		if (!empty($user['email']) && ($verified === true || $verified === 'true')) {
			$email = strtolower((string) $user['email']);
		}

		$nickname = (string) ($user['given_name'] ?? '');
		if ($nickname === '') {
			$nickname = (string) ($user['name'] ?? '');
		}
		$avatarUrl = isset($user['picture']) ? (string) $user['picture'] : null;

		return new OAuthUserInfo($id, $email, $nickname !== '' ? $nickname : null, $avatarUrl);
	}

	protected function displayName(): string
	{
		return 'Google';
	}

	protected function authorizeUrl(): string
	{
		return self::AuthorizeUrl;
	}

	protected function tokenUrl(): string
	{
		return self::TokenUrl;
	}

	protected function authorizeParams(string $state): array
	{
		return [
			'response_type' => 'code',
			'scope' => 'openid email profile',
			'state' => $state,
			// We never store Google tokens.
			'access_type' => 'online',
		];
	}

}
