<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Utils;

use Contributte\Middlewares\IMiddleware;
use GuzzleHttp\Psr7\Utils;
use Nette\Http\IResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Runs before BodySizeMiddleware, which then checks the inflated size against the route's limit. */
class GzipBodyMiddleware implements IMiddleware
{

	// gzip tops out near 1:1000, so one step can grow by at most ~4 MB past the check.
	private const ChunkBytes = 4096;

	private readonly int $maxBytes;

	/** @param array<string, int> $overrides RoutePattern => bytes, the same limits BodySizeMiddleware applies */
	public function __construct(int $maxBytes, array $overrides = [])
	{
		$this->maxBytes = max($maxBytes, ...array_values($overrides));
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, callable $next): ResponseInterface
	{
		$encoding = strtolower(trim($request->getHeaderLine('Content-Encoding')));
		if ($encoding === '' || $encoding === 'identity') {
			return $next($request, $response);
		}
		if ($encoding !== 'gzip') {
			return JsonResponses::error($response, IResponse::S415_UnsupportedMediaType, 'Unsupported request encoding ' . $encoding);
		}

		$compressed = (string) $request->getBody();
		if (strlen($compressed) > $this->maxBytes) {
			return $this->tooLarge($response);
		}

		$inflated = $this->inflate($compressed);
		if ($inflated === false) {
			return JsonResponses::error($response, IResponse::S400_BadRequest, 'The request body is not valid gzip');
		}
		if ($inflated === null) {
			return $this->tooLarge($response);
		}

		return $next(
			$request->withBody(Utils::streamFor($inflated))
				->withoutHeader('Content-Encoding')
				->withHeader('Content-Length', (string) strlen($inflated)),
			$response,
		);
	}

	/** Inflated chunk by chunk so a small bomb is stopped at the limit instead of filling memory; null when over it. */
	private function inflate(string $compressed): string|false|null
	{
		$context = @inflate_init(ZLIB_ENCODING_GZIP); // @ failure is reported by the return value
		if ($context === false) {
			return false;
		}

		$inflated = '';
		$length = strlen($compressed);
		for ($offset = 0; $offset < $length; $offset += self::ChunkBytes) {
			$last = $offset + self::ChunkBytes >= $length;
			$chunk = @inflate_add($context, substr($compressed, $offset, self::ChunkBytes), $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH); // @ corrupt input is reported by the return value
			if ($chunk === false) {
				return false;
			}
			$inflated .= $chunk;
			if (strlen($inflated) > $this->maxBytes) {
				return null;
			}
		}

		return inflate_get_status($context) === ZLIB_STREAM_END ? $inflated : false;
	}

	private function tooLarge(ResponseInterface $response): ResponseInterface
	{
		return JsonResponses::error(
			$response,
			IResponse::S413_RequestEntityTooLarge,
			'The request is too large (at most ' . intdiv($this->maxBytes, 1024 * 1024) . ' MB)',
		);
	}

}
