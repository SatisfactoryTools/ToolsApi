<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\OAuth;

class DiscordProvider extends AbstractAuthorizationCodeProvider
{

	private const AuthorizeUrl = 'https://discord.com/oauth2/authorize';
	private const TokenUrl = 'https://discord.com/api/oauth2/token';
	private const UserUrl = 'https://discord.com/api/users/@me';
	private const AvatarCdn = 'https://cdn.discordapp.com/avatars/';

	public function getKey(): string
	{
		return 'discord';
	}

	public function fetchUserInfo(array $params, string $redirectUri): OAuthUserInfo
	{
		$accessToken = $this->exchangeCode($params, $redirectUri, ['grant_type' => 'authorization_code']);

		$user = $this->getJson(self::UserUrl, ['Authorization' => 'Bearer ' . $accessToken]);

		$id = isset($user['id']) ? (string) $user['id'] : '';
		if ($id === '') {
			throw new OAuthException('Discord did not return an account id');
		}

		$email = null;
		if (!empty($user['email']) && ($user['verified'] ?? false) === true) {
			$email = strtolower((string) $user['email']);
		}

		$nickname = (string) ($user['global_name'] ?? '');
		if ($nickname === '') {
			$nickname = (string) ($user['username'] ?? '');
		}

		$avatarHash = (string) ($user['avatar'] ?? '');
		$avatarUrl = null;
		if ($avatarHash !== '' && preg_match('/^[a-zA-Z0-9_]+$/', $avatarHash) === 1) {
			// Animated avatars have an `a_` prefix and are served as GIF.
			$avatarUrl = self::AvatarCdn . $id . '/' . $avatarHash . (str_starts_with($avatarHash, 'a_') ? '.gif' : '.png');
		}

		return new OAuthUserInfo($id, $email, $nickname !== '' ? $nickname : null, $avatarUrl);
	}

	protected function displayName(): string
	{
		return 'Discord';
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
			'scope' => 'identify email',
			'state' => $state,
			'prompt' => 'none',
		];
	}

}
