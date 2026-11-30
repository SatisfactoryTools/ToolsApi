<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Utils;

use Contributte\Middlewares\IMiddleware;
use Nette\Http\IResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

class CorsMiddleware implements IMiddleware
{

	public const OfficialAppOnlyReason = 'officialAppOnly';

	private const OfficialAppOnlyMessage = 'This API serves only the official Satisfactory Tools app. Forks are welcome, but they need to run their own backend.';

	public function __construct(
		private readonly AllowedOrigins $allowedOrigins,
		private readonly LoggerInterface $logger,
	)
	{
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, callable $next): ResponseInterface
	{
		$origin = $request->getHeaderLine('Origin');

		if ($origin !== '' && !$this->allowedOrigins->allows($origin)) {
			$this->logRejected($request, $origin);

			// The origin header lets a fork's page read the reason on simple requests instead of a bare CORS failure; the body reveals nothing else.
			return $this->withCorsHeaders(
				JsonResponses::error($response, IResponse::S403_Forbidden, self::OfficialAppOnlyMessage, ['reason' => self::OfficialAppOnlyReason]),
				$origin,
			);
		}

		if ($request->getMethod() === 'OPTIONS') {
			return $this->withCorsHeaders($response->withStatus(IResponse::S204_NoContent), $origin);
		}

		return $this->withCorsHeaders($next($request, $response), $origin);
	}

	private function withCorsHeaders(ResponseInterface $response, string $origin): ResponseInterface
	{
		$response = $response->withAddedHeader('Vary', 'Origin');
		if ($origin === '') {
			return $response;
		}

		return $response->withHeader('Access-Control-Allow-Origin', $origin)
			->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, OPTIONS')
			->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization');
	}

	private function logRejected(ServerRequestInterface $request, string $origin): void
	{
		$this->logger->info('Rejected a request from a disallowed origin', [
			'origin' => $origin,
			'method' => $request->getMethod(),
			'path' => $request->getUri()->getPath(),
			'time' => date(DATE_ATOM),
			'ip' => (string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''),
		]);
	}

}
