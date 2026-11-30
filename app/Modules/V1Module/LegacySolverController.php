<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules\V1Module;

use Apitte\Core\Annotation\Controller\Method;
use Apitte\Core\Annotation\Controller\Path;
use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use greeny\SatisfactoryTools\Api\Model\Legacy\LegacyGameDataLoader;
use greeny\SatisfactoryTools\Api\Model\Legacy\LegacySolverException;
use greeny\SatisfactoryTools\Api\Model\Legacy\LegacySolverService;
use JsonException;
use Nette\Http\IResponse;
use Psr\Log\LoggerInterface;

#[Path('/legacy-solver')]
class LegacySolverController extends BaseV1Controller
{

	public function __construct(
		private readonly LegacySolverService $legacySolverService,
		private readonly LegacyGameDataLoader $gameDataLoader,
		private readonly LoggerInterface $logger,
	)
	{
	}

	#[Path('/')]
	#[Method('POST')]
	public function solve(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$body = $this->decodeObject((string) $request->getBody());
		if ($body === null) {
			return $this->error($response, IResponse::S400_BadRequest, 'Request body must be a JSON object');
		}

		$gameVersion = $body['gameVersion'] ?? null;
		if (!is_string($gameVersion) || !$this->gameDataLoader->hasGameVersion($gameVersion)) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field gameVersion must be one of: ' . implode(', ', LegacyGameDataLoader::GAME_VERSIONS));
		}

		$productionRequest = $body['request'] ?? [];
		if (!is_array($productionRequest)) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field request must be an object');
		}

		try {
			$result = $this->legacySolverService->solve($gameVersion, $productionRequest);
		} catch (LegacySolverException $e) {
			if (!$e->isTimeout()) {
				$this->logger->warning('Legacy solver failed: ' . $e->getMessage(), ['exception' => $e]);
			}

			return $e->isTimeout()
				? $this->error($response, IResponse::S504_GatewayTimeout, 'The calculation took too long')
				: $this->error($response, IResponse::S500_InternalServerError, 'The calculation failed');
		}

		// (object) so an empty result is {} and not [], which is what the client expects.
		return $response->writeJsonBody(['result' => (object) $result]);
	}

	/** @return array<string, mixed>|null */
	private function decodeObject(string $body): ?array
	{
		try {
			$decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return null;
		}

		if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
			return null;
		}

		return $decoded;
	}

}
