<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules;

use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use Apitte\Core\UI\Controller\IController;
use greeny\SatisfactoryTools\Api\Model\Entities\User;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\RateLimitExceeded;
use JsonException;
use Nette\Http\IResponse;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

abstract class BaseController implements IController
{

	protected function currentUser(ApiRequest $request): ?User
	{
		$user = $request->getAttribute('user');

		return $user instanceof User ? $user : null;
	}

	/**
	 * No "code" key, unlike JsonResponses::error() for middleware errors: clients already depend on both shapes.
	 * @param array<string, mixed> $extra
	 */
	protected function error(ApiResponse $response, int $status, string $message, array $extra = []): ApiResponse
	{
		return $response->withStatus($status)->writeJsonBody(['error' => $message] + $extra);
	}

	protected function unauthorized(ApiResponse $response): ApiResponse
	{
		return $this->error($response, IResponse::S401_Unauthorized, 'Unauthorized');
	}

	protected function tooManyRequests(ApiResponse $response, RateLimitExceeded $exceeded, ?string $message = null): ApiResponse
	{
		return $this->error(
			$response->withHeader('Retry-After', (string) $exceeded->retryAfter),
			IResponse::S429_TooManyRequests,
			$message ?? $exceeded->getMessage(),
		);
	}

	protected function revisionConflict(ApiResponse $response, string $message, int $currentRevision): ApiResponse
	{
		return $this->error($response, IResponse::S409_Conflict, 'Conflict', [
			'message' => $message,
			'currentRevision' => $currentRevision,
		]);
	}

	/** Parsed here, not by an Apitte type mapper: those only run with its decorator plugin, which is not loaded. */
	protected function getUuidParameter(ApiRequest $request, string $name = 'uuid'): ?UuidInterface
	{
		return $this->toUuid($request->getParameter($name));
	}

	/** Null for anything that is not a valid UUID string, so callers can answer 400/404 instead of failing with 500. */
	protected function toUuid(mixed $value): ?UuidInterface
	{
		return is_string($value) && Uuid::isValid($value) ? Uuid::fromString($value) : null;
	}

	/**
	 * A 400 response when one of the fields holds an array or object, which a (string) cast would turn into a warning
	 * and a 500; null when all of them are absent, null or scalar.
	 * @param array<string, mixed> $body
	 */
	protected function nonScalarField(ApiResponse $response, array $body, string ...$fields): ?ApiResponse
	{
		foreach ($fields as $field) {
			if (isset($body[$field]) && !is_scalar($body[$field])) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field ' . $field . ' must be a string');
			}
		}

		return null;
	}

	/** The trimmed name, or a 400 response; an empty name is only refused when $emptyError is given. */
	protected function validName(ApiResponse $response, mixed $value, ?string $emptyError = null, int $maxLength = 255): string|ApiResponse
	{
		if (!is_string($value)) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field name must be a string');
		}
		$name = trim($value);
		if (mb_strlen($name) > $maxLength) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field name may be at most ' . $maxLength . ' characters long');
		}
		if ($name === '' && $emptyError !== null) {
			return $this->error($response, IResponse::S400_BadRequest, $emptyError);
		}

		return $name;
	}

	/** @return array<string, mixed> */
	protected function parseBody(ApiRequest $request): array
	{
		return $this->parseBodyString((string) $request->getBody());
	}

	/** @return array<string, mixed> */
	protected function parseBodyString(string $body): array
	{
		if ($body === '') {
			return [];
		}
		try {
			$decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return [];
		}

		// A valid JSON scalar decodes fine but callers expect a key/value map.
		return is_array($decoded) ? $decoded : [];
	}

}
