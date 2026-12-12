<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules\V1Module;

use Apitte\Core\Annotation\Controller\Method;
use Apitte\Core\Annotation\Controller\Path;
use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use greeny\SatisfactoryTools\Api\Model\Services\AuthException;
use greeny\SatisfactoryTools\Api\Model\Services\AuthService;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\ClientIp;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\RateLimiter;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\RateLimitExceeded;
use greeny\SatisfactoryTools\Api\Schema\Responses\Auth\TokenResponse;
use Nette\Http\IResponse;

#[Path('/auth')]
class AuthController extends BaseV1Controller
{

	private const int LOGIN_MAX_LENGTH = 64;
	private const int EMAIL_MAX_LENGTH = 255;

	public function __construct(
		private readonly AuthService $authService,
		private readonly RateLimiter $rateLimiter,
	)
	{
	}

	#[Path('/register')]
	#[Method('POST')]
	public function register(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$body = $this->parseBody($request);
		$invalid = $this->nonScalarField($response, $body, 'login', 'email', 'password');
		if ($invalid !== null) {
			return $invalid;
		}

		$login = trim((string) ($body['login'] ?? ''));
		$email = trim((string) ($body['email'] ?? ''));
		$password = (string) ($body['password'] ?? '');

		if ($login === '' || $email === '' || $password === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Fields login, email and password are required');
		}

		if (mb_strlen($login) > self::LOGIN_MAX_LENGTH) {
			return $this->error($response, IResponse::S400_BadRequest, 'Login may be at most ' . self::LOGIN_MAX_LENGTH . ' characters long');
		}

		if (mb_strlen($email) > self::EMAIL_MAX_LENGTH || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return $this->error($response, IResponse::S400_BadRequest, 'Invalid email address');
		}

		if (strlen($password) < 8) {
			return $this->error($response, IResponse::S400_BadRequest, 'Password must be at least 8 characters');
		}

		try {
			$user = $this->authService->register($login, $email, $password);
		} catch (AuthException $e) {
			return $this->error($response, IResponse::S409_Conflict, $e->getMessage());
		}

		// Tokens come with the answer, so a new account is signed in straight away.
		return $response->withStatus(IResponse::S201_Created)
			->writeJsonBody(['message' => 'Account created successfully'] + TokenResponse::fromTokens($this->authService->issueTokensForUser($user))->toArray());
	}

	#[Path('/login')]
	#[Method('POST')]
	public function login(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$body = $this->parseBody($request);
		$invalid = $this->nonScalarField($response, $body, 'login', 'password');
		if ($invalid !== null) {
			return $invalid;
		}

		$login = trim((string) ($body['login'] ?? ''));
		$password = (string) ($body['password'] ?? '');

		if ($login === '' || $password === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Fields login and password are required');
		}

		try {
			$this->rateLimiter->hit('login', ClientIp::of($request) . '|' . mb_strtolower($login));
			$tokens = $this->authService->login($login, $password);
		} catch (RateLimitExceeded $e) {
			return $this->tooManyRequests($response, $e);
		} catch (AuthException) {
			return $this->error($response, IResponse::S401_Unauthorized, 'Wrong username or password.');
		}

		return $response->writeJsonBody(TokenResponse::fromTokens($tokens)->toArray());
	}

	#[Path('/refresh')]
	#[Method('POST')]
	public function refresh(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$body = $this->parseBody($request);
		$invalid = $this->nonScalarField($response, $body, 'refreshToken');
		if ($invalid !== null) {
			return $invalid;
		}

		$refreshToken = trim((string) ($body['refreshToken'] ?? ''));

		if ($refreshToken === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Field refreshToken is required');
		}

		try {
			$tokens = $this->authService->refreshTokens($refreshToken);
		} catch (AuthException) {
			return $this->error($response, IResponse::S401_Unauthorized, 'Invalid or expired refresh token');
		}

		return $response->writeJsonBody(TokenResponse::fromTokens($tokens)->toArray());
	}

	#[Path('/logout')]
	#[Method('POST')]
	public function logout(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$body = $this->parseBody($request);
		$invalid = $this->nonScalarField($response, $body, 'refreshToken');
		if ($invalid !== null) {
			return $invalid;
		}

		$refreshToken = trim((string) ($body['refreshToken'] ?? ''));

		if ($refreshToken !== '') {
			$this->authService->logout($refreshToken);
		}

		return $response->writeJsonBody(['message' => 'Logged out successfully']);
	}

	#[Path('/forgot-password')]
	#[Method('POST')]
	public function forgotPassword(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$body = $this->parseBody($request);
		$invalid = $this->nonScalarField($response, $body, 'email');
		if ($invalid !== null) {
			return $invalid;
		}

		$email = trim((string) ($body['email'] ?? ''));

		if ($email === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Field email is required');
		}

		// Always return 200 to prevent email enumeration
		$this->authService->forgotPassword($email);

		return $response->writeJsonBody(['message' => 'If that email is registered, a reset link has been sent']);
	}

	#[Path('/reset-password')]
	#[Method('POST')]
	public function resetPassword(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$body = $this->parseBody($request);
		$invalid = $this->nonScalarField($response, $body, 'token', 'password');
		if ($invalid !== null) {
			return $invalid;
		}

		$token = trim((string) ($body['token'] ?? ''));
		$password = (string) ($body['password'] ?? '');

		if ($token === '' || $password === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Fields token and password are required');
		}

		if (strlen($password) < 8) {
			return $this->error($response, IResponse::S400_BadRequest, 'Password must be at least 8 characters');
		}

		try {
			$this->authService->resetPassword($token, $password);
		} catch (AuthException) {
			return $this->error($response, IResponse::S400_BadRequest, 'Invalid or expired password reset token');
		}

		return $response->writeJsonBody(['message' => 'Password updated successfully']);
	}

}
