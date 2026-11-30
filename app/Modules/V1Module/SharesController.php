<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules\V1Module;

use Apitte\Core\Annotation\Controller\Method;
use Apitte\Core\Annotation\Controller\Path;
use Apitte\Core\Annotation\Controller\RequestParameter;
use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use Apitte\Core\Schema\EndpointParameter;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use greeny\SatisfactoryTools\Api\Model\Repositories\FolderRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\PlanRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\VersionRepository;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\ClientIp;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\RateLimiter;
use greeny\SatisfactoryTools\Api\Model\Services\RateLimit\RateLimitExceeded;
use greeny\SatisfactoryTools\Api\Model\Services\ShareInputException;
use greeny\SatisfactoryTools\Api\Model\Services\ShareService;
use Nette\Http\IResponse;

#[Path('/shares')]
class SharesController extends BaseV1Controller
{

	private const array TYPES = ['folder', 'plan'];

	public function __construct(
		private readonly ShareService $shareService,
		private readonly VersionRepository $versionRepository,
		private readonly FolderRepository $folderRepository,
		private readonly PlanRepository $planRepository,
		private readonly RateLimiter $rateLimiter,
	)
	{
	}

	#[Path('/')]
	#[Method('POST')]
	public function create(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);

		$body = $this->parseBody($request);
		$invalid = $this->nonScalarField($response, $body, 'type', 'version', 'id');
		if ($invalid !== null) {
			return $invalid;
		}

		$type = trim((string) ($body['type'] ?? ''));
		$versionId = trim((string) ($body['version'] ?? ''));
		$hasRoot = array_key_exists('root', $body);
		$id = trim((string) ($body['id'] ?? ''));

		if (!in_array($type, self::TYPES, true)) {
			return $this->error($response, IResponse::S400_BadRequest, "Field type must be one of: " . implode(', ', self::TYPES));
		}

		if ($versionId === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Field version is required');
		}

		$versionUuid = $this->toUuid($versionId);
		if ($versionUuid === null) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field version must be a valid UUID');
		}

		if ($hasRoot && $id !== '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Provide either id (a tree stored on the server) or root (a tree sent with the request), not both');
		}

		if (!$hasRoot && $id === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Field id or root is required');
		}

		$version = $this->versionRepository->getByUuid($versionUuid);
		if ($version === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Version not found');
		}

		if ($hasRoot) {
			try {
				$this->rateLimiter->hit('anonymousShare', ClientIp::of($request));
			} catch (RateLimitExceeded $e) {
				return $this->tooManyRequests($response, $e);
			}

			try {
				$share = $this->shareService->shareTree($user, $version, $type, $body['root']);
			} catch (ShareInputException $e) {
				return $this->error($response, IResponse::S400_BadRequest, $e->getMessage());
			}
		} else {
			if ($user === null) {
				return $this->unauthorized($response);
			}

			$uuid = $this->toUuid($id);
			if ($uuid === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field id must be a valid UUID');
			}

			if ($type === 'folder') {
				$folder = $this->folderRepository->getByUuidAndUserAndVersion($uuid, $user, $version);
				if ($folder === null) {
					return $this->error($response, IResponse::S404_NotFound, 'Folder not found');
				}
				$share = $this->shareService->shareFolder($user, $version, $folder);
			} else {
				$plan = $this->planRepository->getByUuidAndUserAndVersion($uuid, $user, $version);
				if ($plan === null) {
					return $this->error($response, IResponse::S404_NotFound, 'Plan not found');
				}
				$share = $this->shareService->sharePlan($user, $version, $plan);
			}
		}

		return $response->withStatus(IResponse::S201_Created)->writeJsonBody([
			'share' => $share->uuid->toString(),
			'type' => $share->type,
			'createdAt' => $share->createdAt->format('c'),
		]);
	}

	// Must stay declared above get(): routes match in declaration order and /{uuid} would swallow /visited.
	#[Path('/visited')]
	#[Method('GET')]
	public function visitedList(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);
		if ($user === null) {
			return $this->unauthorized($response);
		}

		return $response->writeJsonBody($this->shareService->visitedShares($user));
	}

	#[Path('/visited/{uuid}')]
	#[Method('PUT')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function visitedPut(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);
		if ($user === null) {
			return $this->unauthorized($response);
		}

		try {
			$recorded = $this->shareService->recordVisit($user, (string) $request->getParameter('uuid'));
		} catch (UniqueConstraintViolationException) {
			// A concurrent request inserted the same entry first; the visit is recorded either way.
			$recorded = true;
		}

		if (!$recorded) {
			return $this->error($response, IResponse::S404_NotFound, 'Share not found');
		}

		return $response->withStatus(IResponse::S204_NoContent);
	}

	#[Path('/visited/{uuid}')]
	#[Method('DELETE')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function visitedDelete(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);
		if ($user === null) {
			return $this->unauthorized($response);
		}

		$this->shareService->forgetVisit($user, (string) $request->getParameter('uuid'));

		return $response->withStatus(IResponse::S204_NoContent);
	}

	#[Path('/{uuid}')]
	#[Method('GET')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function get(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$snapshot = $this->shareService->present((string) $request->getParameter('uuid'));
		if ($snapshot === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Share not found');
		}

		return $response->writeJsonBody($snapshot);
	}

}
