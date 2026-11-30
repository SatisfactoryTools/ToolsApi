<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\OAuth;

/** GitHub may hide the email on the profile, so it's read from the dedicated emails endpoint. */
class GithubProvider extends AbstractAuthorizationCodeProvider
{

	private const AuthorizeUrl = 'https://github.com/login/oauth/authorize';
	private const TokenUrl = 'https://github.com/login/oauth/access_token';
	private const UserUrl = 'https://api.github.com/user';
	private const EmailsUrl = 'https://api.github.com/user/emails';

	public function getKey(): string
	{
		return 'github';
	}

	public function fetchUserInfo(array $params, string $redirectUri): OAuthUserInfo
	{
		// GitHub's token endpoint needs no grant_type.
		$accessToken = $this->exchangeCode($params, $redirectUri);

		$authHeader = ['Authorization' => 'Bearer ' . $accessToken];

		$user = $this->getJson(self::UserUrl, $authHeader);
		$id = isset($user['id']) ? (string) $user['id'] : '';
		if ($id === '') {
			throw new OAuthException('GitHub did not return an account id');
		}

		$nickname = isset($user['login']) ? (string) $user['login'] : null;
		$avatarUrl = isset($user['avatar_url']) ? (string) $user['avatar_url'] : null;

		return new OAuthUserInfo($id, $this->resolveEmail($authHeader), $nickname, $avatarUrl);
	}

	protected function displayName(): string
	{
		return 'GitHub';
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
			'scope' => 'read:user user:email',
			'state' => $state,
			'allow_signup' => 'true',
		];
	}

	/** @param array<string, string> $authHeader */
	private function resolveEmail(array $authHeader): ?string
	{
		$emails = $this->getJson(self::EmailsUrl, $authHeader);

		$primary = null;
		$fallback = null;
		foreach ($emails as $entry) {
			if (!is_array($entry) || empty($entry['email']) || ($entry['verified'] ?? false) !== true) {
				continue;
			}
			$address = strtolower((string) $entry['email']);
			if (($entry['primary'] ?? false) === true) {
				$primary = $address;
			}
			$fallback ??= $address;
		}

		return $primary ?? $fallback;
	}

}
