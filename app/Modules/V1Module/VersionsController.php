<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules\V1Module;

use Apitte\Core\Annotation\Controller\Method;
use Apitte\Core\Annotation\Controller\Path;
use Apitte\Core\Annotation\Controller\RequestParameter;
use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use Apitte\Core\Schema\EndpointParameter;
use greeny\SatisfactoryTools\Api\Model\Repositories\PlanRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\VersionRepository;
use greeny\SatisfactoryTools\Api\Model\Services\CustomVersionCreator;
use greeny\SatisfactoryTools\Api\Model\Services\CustomVersionFileService;
use greeny\SatisfactoryTools\Api\Model\Services\CustomVersionRefusal;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\ClientIp;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\RateLimiter;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\RateLimitExceeded;
use greeny\SatisfactoryTools\Api\Model\Services\WorldDataException;
use greeny\SatisfactoryTools\Api\Model\Services\WorldDataService;
use greeny\SatisfactoryTools\Api\Schema\Responses\VersionResponse;
use Nette\Http\IResponse;
use Psr\Log\LoggerInterface;

#[Path('/versions')]
class VersionsController extends BaseV1Controller
{

	private const int LINK_MAX_IDS = 200;

	public function __construct(
		private readonly VersionRepository $versionRepository,
		private readonly PlanRepository $planRepository,
		private readonly CustomVersionFileService $fileService,
		private readonly CustomVersionCreator $customVersionCreator,
		private readonly WorldDataService $worldDataService,
		private readonly RateLimiter $rateLimiter,
		private readonly LoggerInterface $logger,
	)
	{
	}

	#[Path('/world-data')]
	#[Method('POST')]
	public function worldData(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$body = $this->parseBody($request);

		$seed = $body['seed'] ?? 0;
		if (!is_int($seed)) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field seed must be an integer');
		}
		if ($seed < -2147483648 || $seed > 2147483647) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field seed must fit in a 32-bit signed integer');
		}

		$invalid = $this->nonScalarField($response, $body, 'mode');
		if ($invalid !== null) {
			return $invalid;
		}
		$mode = trim((string) ($body['mode'] ?? WorldDataService::DEFAULT_MODE));
		if (!in_array($mode, WorldDataService::MODES, true)) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field mode is invalid', ['allowed' => WorldDataService::MODES]);
		}

		$invalid = $this->nonScalarField($response, $body, 'purity');
		if ($invalid !== null) {
			return $invalid;
		}
		$purity = trim((string) ($body['purity'] ?? WorldDataService::DEFAULT_PURITY));
		if (!in_array($purity, WorldDataService::PURITY_SETTINGS, true)) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field purity is invalid', ['allowed' => WorldDataService::PURITY_SETTINGS]);
		}

		$ip = ClientIp::of($request);
		try {
			$data = $this->worldDataService->generate(
				$seed,
				$mode,
				$purity,
				fn () => $this->rateLimiter->hit('worldData', $ip),
			);
		} catch (RateLimitExceeded $e) {
			return $this->tooManyRequests($response, $e);
		} catch (WorldDataException $e) {
			$this->logger->warning('World data generation failed: ' . $e->getMessage(), ['exception' => $e]);

			return $this->error($response, IResponse::S502_BadGateway, 'Could not generate world data');
		}

		return $response->writeJsonBody($data);
	}

	#[Path('/')]
	#[Method('GET')]
	public function get(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);

		$versions = $user !== null
			? $this->versionRepository->getVisibleToUser($user)
			: $this->versionRepository->getPublic();

		return $response->writeJsonBody(VersionResponse::fromArray($versions));
	}

	// Must stay declared above detail(): routes match in declaration order and /{uuid} would swallow this path.
	#[Path('/plan-counts')]
	#[Method('GET')]
	public function planCounts(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);
		if ($user === null) {
			return $this->unauthorized($response);
		}

		$versions = [];
		foreach ($this->planRepository->getSummaryByVersionForUser($user) as $versionId => $summary) {
			$versions[$versionId] = [
				'planCount' => $summary['planCount'],
				'lastPlanUpdatedAt' => $summary['lastUpdatedAt']->format('c'),
			];
		}

		// An empty map must serialize as {} rather than [].
		return $response->writeJsonBody(['versions' => (object) $versions]);
	}

	#[Path('/{uuid}')]
	#[Method('GET')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function detail(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$uuid = (string) $request->getParameter('uuid');

		$version = $this->versionRepository->getBySlugOrUuid($uuid);
		if ($version === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Version not found');
		}

		return $response->writeJsonBody(VersionResponse::fromEntity($version)->toArray());
	}

	#[Path('/{uuid}/data')]
	#[Method('POST')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function ensureData(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$uuid = $this->getUuidParameter($request);
		$version = $uuid !== null ? $this->versionRepository->getByUuid($uuid) : null;
		if ($version === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Version not found');
		}

		if ($this->fileService->ensureFile($version)) {
			$this->versionRepository->save($version);
		}

		return $response->writeJsonBody([
			'id' => $version->uuid->toString(),
			'dataPath' => $version->dataPath,
		]);
	}

	#[Path('/')]
	#[Method('POST')]
	public function create(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		try {
			[$version, $created] = $this->customVersionCreator->create($this->parseBody($request), $this->currentUser($request), ClientIp::of($request));
		} catch (CustomVersionRefusal $refusal) {
			return $this->error(
				$refusal->retryAfter !== null ? $response->withHeader('Retry-After', (string) $refusal->retryAfter) : $response,
				$refusal->status,
				$refusal->getMessage(),
				$refusal->extra,
			);
		}

		return $response->withStatus($created ? IResponse::S201_Created : IResponse::S200_OK)
			->writeJsonBody(VersionResponse::fromEntity($version)->toArray());
	}

	#[Path('/link')]
	#[Method('POST')]
	public function link(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);
		if ($user === null) {
			return $this->unauthorized($response);
		}

		$body = $this->parseBody($request);

		$ids = $body['versions'] ?? null;
		if (!is_array($ids)) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field versions must be an array of version UUIDs');
		}

		if (count($ids) > self::LINK_MAX_IDS) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field versions may contain at most ' . self::LINK_MAX_IDS . ' entries');
		}

		foreach ($ids as $id) {
			if (!is_scalar($id)) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field versions must be an array of version UUIDs');
			}
		}

		$linked = [];
		$notFound = [];
		$dirty = false;
		foreach ($ids as $id) {
			$id = (string) $id;
			$uuid = $this->toUuid($id);
			$version = $uuid !== null ? $this->versionRepository->getByUuid($uuid) : null;
			if ($version === null || !$version->custom) {
				$notFound[] = $id;
				continue;
			}

			if (!$version->users->contains($user)) {
				$version->users->add($user);
				$this->versionRepository->save($version, flush: false);
				$dirty = true;
			}
			$linked[] = $version->uuid->toString();
		}

		if ($dirty) {
			$this->versionRepository->flush();
		}

		return $response->writeJsonBody([
			'linked' => $linked,
			'notFound' => $notFound,
		]);
	}

	// The version itself stays: others may still reference it; the prune job reclaims unused files.
	#[Path('/{uuid}/link')]
	#[Method('DELETE')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function unlink(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);
		if ($user === null) {
			return $this->unauthorized($response);
		}

		$uuid = $this->getUuidParameter($request);
		$version = $uuid !== null ? $this->versionRepository->getByUuid($uuid) : null;
		if ($version === null || !$version->custom) {
			return $this->error($response, IResponse::S404_NotFound, 'Version not found');
		}

		if ($version->users->removeElement($user)) {
			$this->versionRepository->save($version);
		}

		return $response->withStatus(IResponse::S204_NoContent);
	}

}
