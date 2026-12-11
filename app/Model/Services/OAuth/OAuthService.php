<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\OAuth;

use DateTimeImmutable;
use greeny\SatisfactoryTools\Api\Model\Entities\OAuthIdentity;
use greeny\SatisfactoryTools\Api\Model\Entities\OAuthState;
use greeny\SatisfactoryTools\Api\Model\Entities\User;
use greeny\SatisfactoryTools\Api\Model\Repositories\OAuthIdentityRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\OAuthStateRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\UserRepository;
use greeny\SatisfactoryTools\Api\Model\Services\AuthException;
use greeny\SatisfactoryTools\Api\Model\Services\AuthService;
use greeny\SatisfactoryTools\Api\Model\Services\Supporters\SupporterService;
use Nette\Utils\Random;
use Psr\Log\LoggerInterface;
use Throwable;

class OAuthService
{

	private const int DESKTOP_RESULT_GRACE = 60;
	private const int CONFIRM_CODE_LENGTH = 6;
	private const string CONFIRM_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	private const int CONFIRM_ATTEMPTS = 5;

	/** Longer than a provider request can take (AbstractOAuthProvider's 15 s timeout). */
	private const int PREFETCH_WAIT_SECONDS = 20;
	private const int PREFETCH_POLL_MICROSECONDS = 250_000;

	public function __construct(
		private readonly OAuthProviderRegistry $registry,
		private readonly OAuthStateRepository $stateRepository,
		private readonly OAuthIdentityRepository $identityRepository,
		private readonly UserRepository $userRepository,
		private readonly AuthService $authService,
		private readonly SupporterService $supporterService,
		private readonly LoggerInterface $logger,
		private readonly string $callbackBaseUrl,
		private readonly int $stateTtl,
	)
	{
	}

	/** @return list<string> */
	public function getProviderKeys(): array
	{
		return $this->registry->keys();
	}

	public function hasProvider(string $providerKey): bool
	{
		return $this->registry->has($providerKey);
	}

	/** @return array{authorizationUrl: string, state: string, pollToken?: string, confirmCode?: string} */
	public function start(string $providerKey, ?User $linkUser = null, bool $desktop = false): array
	{
		$provider = $this->registry->get($providerKey);
		$this->stateRepository->deleteExpired();

		$state = new OAuthState();
		$state->state = Random::generate(48, '0-9a-zA-Z');
		$state->provider = $providerKey;
		$state->linkUser = $linkUser;
		$state->pollToken = $desktop ? Random::generate(48, '0-9a-zA-Z') : null;
		$state->confirmCode = $desktop ? $this->generateConfirmCode() : null;
		$state->expiresAt = new DateTimeImmutable('+' . $this->stateTtl . ' seconds');
		$state->createdAt = new DateTimeImmutable();
		$this->stateRepository->save($state);

		$result = [
			'authorizationUrl' => $provider->getAuthorizationUrl($state->state, $this->redirectUriFor($providerKey)),
			'state' => $state->state,
		];
		if ($state->pollToken !== null) {
			$result['pollToken'] = $state->pollToken;
			$result['confirmCode'] = $state->confirmCode;
		}

		return $result;
	}

	/**
	 * The state alone proves nothing about who finishes the flow: anyone can start one and send the provider
	 * link to someone else. So a browser flow must come back to the browser that started it ($startedHere,
	 * which the frontend knows from its own record of the state), a link flow must come back signed in as the
	 * account being linked, and a desktop flow must be confirmed with the code shown in the app.
	 * @param array<string, mixed> $params
	 * @throws OAuthConfirmationRequired
	 */
	public function handleCallback(string $providerKey, array $params, ?User $requestUser = null, bool $startedHere = false, string $confirmCode = ''): OAuthCallbackResult
	{
		$provider = $this->registry->get($providerKey);

		$stateValue = is_string($params['state'] ?? null) ? $params['state'] : '';
		if ($stateValue === '') {
			throw new OAuthException('Missing OAuth state');
		}

		$state = $this->stateRepository->getByState($stateValue);
		if ($state === null || $state->provider !== $providerKey) {
			$this->logRejectedState('unknown', $providerKey, $state);
			throw new OAuthException('This sign-in link is not valid. Please start signing in again.');
		}
		if ($state->completedAt !== null) {
			$this->logRejectedState('used', $providerKey, $state);
			throw new OAuthException('This sign-in link has already been used. If you are not signed in, please start signing in again.');
		}
		if ($state->expiresAt < new DateTimeImmutable()) {
			$this->logRejectedState('expired', $providerKey, $state);
			throw new OAuthException('Signing in took too long and the link has expired. Please start signing in again.');
		}

		$linkUser = $state->linkUser;

		if ($state->pollToken === null) {
			// State is single-use: consume it before doing anything else.
			$state->completedAt = new DateTimeImmutable();
			$this->stateRepository->save($state);

			if (!$startedHere) {
				throw new OAuthException('This sign-in was started in another browser. Please start it again here.');
			}
			if ($linkUser !== null && $requestUser?->id !== $linkUser->id) {
				throw new OAuthException('Please sign in to the account you are connecting ' . ucfirst($providerKey) . ' to, then try again.');
			}

			return $this->exchange($provider, $providerKey, $params, $linkUser, $state);
		}

		$this->confirmDesktop($state, $confirmCode);

		try {
			return $this->exchange($provider, $providerKey, $params, $linkUser, $state)->forDesktop($state);
		} catch (AuthException $e) {
			$this->completeDesktop($state, ['error' => $e->getMessage()]);
			throw $e;
		} catch (Throwable $e) {
			// Without a result the app would keep polling until the state expires.
			$this->completeDesktop($state, ['error' => 'Signing in did not work. Please try again.']);
			throw $e;
		}
	}

	private function logRejectedState(string $reason, string $providerKey, ?OAuthState $state): void
	{
		$now = new DateTimeImmutable();
		// Info, not warning: the user gets a clear message, and the causes seen so far are their own (a reloaded
		// callback page, a callback URL revisited from history, a link opened after the state was cleaned up).
		$this->logger->info('OAuth callback rejected: ' . $reason, [
			'provider' => $providerKey,
			'stateProvider' => $state?->provider,
			'desktop' => $state !== null && $state->pollToken !== null,
			'ageSeconds' => $state !== null ? $now->getTimestamp() - $state->createdAt->getTimestamp() : null,
			'sinceCompletedSeconds' => $state?->completedAt !== null ? $now->getTimestamp() - $state->completedAt->getTimestamp() : null,
		]);
	}

	/**
	 * Called by the website's index.php the moment the provider redirects back, before the app has loaded. The code is
	 * single-use and short-lived (Discord's expires within minutes), and on a slow connection the app can take longer
	 * than that to start and send it. Nothing is returned: the identity waits on the state for handleCallback(), which
	 * still runs every check, and only a callback with the same parameters can use it.
	 * @param array<string, mixed> $params
	 */
	public function prefetch(string $providerKey, array $params): void
	{
		$stateValue = is_string($params['state'] ?? null) ? $params['state'] : '';
		$state = $stateValue !== '' ? $this->stateRepository->getByState($stateValue) : null;
		if ($state === null || $state->provider !== $providerKey || $state->expiresAt < new DateTimeImmutable()) {
			return;
		}
		if (!$this->stateRepository->claimPrefetch($state)) {
			return;
		}

		$info = null;
		try {
			$info = $this->registry->get($providerKey)->fetchUserInfo($params, $this->redirectUriFor($providerKey));
		} catch (AuthException) {
			// Already logged by the provider; the callback reports the failure to the user.
		} finally {
			$state->prefetch = [
				'paramsHash' => $this->paramsHash($params),
				'paramHashes' => $this->paramHashes($params),
				'user' => $info?->toArray(),
			];
			$this->stateRepository->save($state);
		}
	}

	/** @param array<string, mixed> $params */
	private function fetchUserInfo(OAuthProviderInterface $provider, string $providerKey, array $params, OAuthState $state): OAuthUserInfo
	{
		$this->waitForPrefetch($state);

		$prefetch = $state->prefetch;
		if ($prefetch !== null && hash_equals($prefetch['paramsHash'], $this->paramsHash($params))) {
			$info = is_array($prefetch['user']) ? OAuthUserInfo::fromArray($prefetch['user']) : null;
			if ($info !== null) {
				return $info;
			}
		} elseif ($prefetch !== null) {
			$this->logger->warning('OAuth prefetch parameters differ from the callback', [
				'provider' => $providerKey,
			] + $this->paramsDiff($prefetch['paramHashes'] ?? null, $params));
		}

		// No usable prefetch (index.php absent, or it failed): the code may still be valid, so redeem it here.
		return $provider->fetchUserInfo($params, $this->redirectUriFor($providerKey));
	}

	/** A prefetch still talking to the provider holds the code; redeeming it here too would make one of the two fail. */
	private function waitForPrefetch(OAuthState $state): void
	{
		if ($state->prefetchStartedAt === null) {
			return;
		}
		$deadline = $state->prefetchStartedAt->getTimestamp() + self::PREFETCH_WAIT_SECONDS;
		while ($state->prefetch === null && time() < $deadline) {
			usleep(self::PREFETCH_POLL_MICROSECONDS);
			$this->stateRepository->reload($state);
		}
	}

	/** @param array<string, mixed> $params */
	private function paramsHash(array $params): string
	{
		$strings = array_filter($params, 'is_string');
		ksort($strings);

		return hash('sha256', (string) json_encode($strings));
	}

	/**
	 * Per-parameter digests, so a mismatch can be narrowed down to the keys that differ without storing the values.
	 * @param array<string, mixed> $params
	 * @return array<string, string>
	 */
	private function paramHashes(array $params): array
	{
		$hashes = [];
		foreach (array_filter($params, 'is_string') as $key => $value) {
			$hashes[(string) $key] = substr(hash('sha256', $value), 0, 16);
		}

		return $hashes;
	}

	/**
	 * Key names only: the values may be single-use codes.
	 * @param mixed $prefetchHashes Absent on states prefetched before paramHashes existed.
	 * @param array<string, mixed> $params
	 * @return array<string, list<string>>
	 */
	private function paramsDiff(mixed $prefetchHashes, array $params): array
	{
		if (!is_array($prefetchHashes)) {
			return [];
		}
		$callbackHashes = $this->paramHashes($params);

		return [
			'onlyInPrefetch' => array_values(array_map('strval', array_keys(array_diff_key($prefetchHashes, $callbackHashes)))),
			'onlyInCallback' => array_values(array_map('strval', array_keys(array_diff_key($callbackHashes, $prefetchHashes)))),
			'valueDiffers' => array_values(array_map('strval', array_keys(array_diff_assoc(array_intersect_key($callbackHashes, $prefetchHashes), $prefetchHashes)))),
		];
	}

	/** @throws OAuthConfirmationRequired */
	private function confirmDesktop(OAuthState $state, string $confirmCode): void
	{
		$confirmCode = strtoupper((string) preg_replace('~[\s-]+~', '', $confirmCode));
		if ($confirmCode === '') {
			throw new OAuthConfirmationRequired();
		}
		if ($state->confirmCode !== null && hash_equals($state->confirmCode, $confirmCode)) {
			return;
		}

		$state->confirmAttempts++;
		if ($state->confirmAttempts >= self::CONFIRM_ATTEMPTS) {
			$this->completeDesktop($state, ['error' => 'The confirmation code was entered wrongly too many times. Please start signing in again.']);
			throw new OAuthException('The code was entered wrongly too many times. Please start signing in again in the desktop app.');
		}
		$this->stateRepository->save($state);

		throw new OAuthException('The code does not match the one shown in the desktop app.');
	}

	private function generateConfirmCode(): string
	{
		return Random::generate(self::CONFIRM_CODE_LENGTH, self::CONFIRM_CODE_ALPHABET);
	}

	/** @param array<string, mixed> $result */
	public function completeDesktop(OAuthState $state, array $result): void
	{
		$now = new DateTimeImmutable();
		$state->result = $result;
		$state->completedAt = $now;
		// Leave the app a moment to collect a result that lands just before the state expires.
		$minimumExpiry = $now->modify('+' . self::DESKTOP_RESULT_GRACE . ' seconds');
		if ($state->expiresAt < $minimumExpiry) {
			$state->expiresAt = $minimumExpiry;
		}
		$this->stateRepository->save($state);
	}

	public function findDesktopState(string $stateValue, string $pollToken): ?OAuthState
	{
		if ($stateValue === '' || $pollToken === '') {
			return null;
		}

		$state = $this->stateRepository->getByState($stateValue);
		if ($state === null || $state->pollToken === null || !hash_equals($state->pollToken, $pollToken)) {
			return null;
		}
		if ($state->expiresAt < new DateTimeImmutable()) {
			$this->stateRepository->delete($state);

			return null;
		}

		return $state;
	}

	/** @return array<string, mixed> */
	public function consumeDesktopResult(OAuthState $state): array
	{
		$result = $state->result ?? ['error' => 'Sign-in failed'];
		$this->stateRepository->delete($state);

		return $result;
	}

	/** @return list<array{provider: string, email: string|null, nickname: string|null, avatarUrl: string|null, connectedAt: string, canDisconnect: bool}> */
	public function listConnections(User $user): array
	{
		$identities = $this->identityRepository->findAllForUser($user);

		// A password-less account must keep at least one connection, so its single remaining connection is not removable.
		$removable = $user->passwordHash !== null || count($identities) > 1;

		$result = [];
		foreach ($identities as $identity) {
			$result[] = [
				'provider' => $identity->provider,
				'email' => $identity->email,
				'nickname' => $identity->nickname,
				'avatarUrl' => $identity->avatarUrl,
				'connectedAt' => $identity->createdAt->format(DATE_ATOM),
				'canDisconnect' => $removable,
			];
		}

		return $result;
	}

	public function unlink(User $user, string $providerKey): void
	{
		if (!$this->registry->has($providerKey)) {
			throw new OAuthException('Unknown OAuth provider: ' . $providerKey);
		}

		$identity = $this->identityRepository->getByUserAndProvider($user, $providerKey);
		if ($identity === null) {
			throw new OAuthException('No ' . $providerKey . ' connection to remove');
		}

		if ($user->passwordHash === null && $this->identityRepository->countForUser($user) <= 1) {
			throw new OAuthException('Cannot remove your only sign-in method. Set a password first.');
		}

		$this->identityRepository->delete($identity);
	}

	/** @param array<string, mixed> $params */
	private function exchange(OAuthProviderInterface $provider, string $providerKey, array $params, ?User $linkUser, OAuthState $state): OAuthCallbackResult
	{
		$info = $this->fetchUserInfo($provider, $providerKey, $params, $state);

		$result = $linkUser !== null
			? $this->link($linkUser, $providerKey, $info)
			: $this->loginOrSignup($providerKey, $info);

		// Every sign-in and every newly linked provider may bring an email that is on the supporter list.
		$this->supporterService->syncUser($result->user);

		return $result;
	}

	private function link(User $user, string $providerKey, OAuthUserInfo $info): OAuthCallbackResult
	{
		$existing = $this->identityRepository->getByProviderAccount($providerKey, $info->providerUserId);
		if ($existing !== null) {
			if ($existing->user->id === $user->id) {
				$this->refreshProfile($existing, $info);

				return OAuthCallbackResult::linkedTo($user, $providerKey); // already linked - idempotent
			}
			throw new OAuthException('This ' . $providerKey . ' account is already linked to another user');
		}

		if ($this->identityRepository->getByUserAndProvider($user, $providerKey) !== null) {
			throw new OAuthException('Your account already has a ' . $providerKey . ' connection');
		}

		$this->createIdentity($user, $providerKey, $info);

		return OAuthCallbackResult::linkedTo($user, $providerKey);
	}

	private function loginOrSignup(string $providerKey, OAuthUserInfo $info): OAuthCallbackResult
	{
		$identity = $this->identityRepository->getByProviderAccount($providerKey, $info->providerUserId);
		if ($identity !== null) {
			$this->refreshProfile($identity, $info);

			return OAuthCallbackResult::authenticated(
				$identity->user,
				$this->authService->issueTokensForUser($identity->user),
				$providerKey,
			);
		}

		if ($info->email === null) {
			throw new OAuthException(
				ucfirst($providerKey) . ' does not provide an email address, so it cannot be used to sign up. '
				. 'Please sign in with another method first, then link ' . ucfirst($providerKey) . ' from your account settings.',
			);
		}

		$email = $info->email;
		$user = $this->userRepository->withAccountLock(function () use ($providerKey, $info, $email): User {
			$user = $this->userRepository->getByEmail(strtolower($email)) ?? $this->createUserFromOAuth($email);
			$this->createIdentity($user, $providerKey, $info);

			return $user;
		});

		return OAuthCallbackResult::authenticated(
			$user,
			$this->authService->issueTokensForUser($user),
			$providerKey,
		);
	}

	private function createIdentity(User $user, string $providerKey, OAuthUserInfo $info): OAuthIdentity
	{
		$identity = new OAuthIdentity();
		$identity->provider = $providerKey;
		$identity->providerUserId = $info->providerUserId;
		$identity->user = $user;
		$identity->email = $info->email;
		$identity->nickname = $info->nickname;
		$identity->avatarUrl = $info->avatarUrl;
		$identity->createdAt = new DateTimeImmutable();

		$this->identityRepository->save($identity);

		return $identity;
	}

	/** A provider reporting nothing this time (e.g. Steam without an API key) keeps the stored nickname/avatar rather than wiping it. */
	private function refreshProfile(OAuthIdentity $identity, OAuthUserInfo $info): void
	{
		$changed = false;
		if ($info->nickname !== null && $info->nickname !== $identity->nickname) {
			$identity->nickname = $info->nickname;
			$changed = true;
		}
		if ($info->avatarUrl !== null && $info->avatarUrl !== $identity->avatarUrl) {
			$identity->avatarUrl = $info->avatarUrl;
			$changed = true;
		}
		if ($changed) {
			$this->identityRepository->save($identity);
		}
	}

	private function createUserFromOAuth(string $email): User
	{
		$user = new User();
		$user->login = $this->generateUniqueLogin($email);
		$user->email = strtolower($email);
		$user->passwordHash = null;
		$user->createdAt = new DateTimeImmutable();

		$this->userRepository->save($user);

		return $user;
	}

	private function generateUniqueLogin(string $email): string
	{
		$base = (string) preg_replace('/[^a-zA-Z0-9_.-]/', '', explode('@', $email)[0]);
		$base = substr($base, 0, 40);
		if ($base === '') {
			$base = 'user';
		}

		$login = $base;
		$suffix = 0;
		while ($this->userRepository->getByLogin($login) !== null) {
			$suffix++;
			$login = $base . $suffix;
		}

		return $login;
	}

	private function redirectUriFor(string $providerKey): string
	{
		return rtrim($this->callbackBaseUrl, '/') . '/' . $providerKey;
	}

}
