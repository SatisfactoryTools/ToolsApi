<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules\V1Module;

use Apitte\Core\Annotation\Controller\Method;
use Apitte\Core\Annotation\Controller\Path;
use Apitte\Core\Annotation\Controller\RequestParameter;
use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use Apitte\Core\Schema\EndpointParameter;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use greeny\SatisfactoryTools\Api\Model\Entities\Folder;
use greeny\SatisfactoryTools\Api\Model\Entities\Plan;
use greeny\SatisfactoryTools\Api\Model\Repositories\FolderRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\PlanRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\VersionRepository;
use greeny\SatisfactoryTools\Api\Model\Services\UserQuotas;
use greeny\SatisfactoryTools\Api\Schema\Responses\PlanResponse;
use Nette\Http\IResponse;

#[Path('/versions')]
class PlansController extends VersionScopedController
{

	public function __construct(
		private readonly PlanRepository $planRepository,
		VersionRepository $versionRepository,
		private readonly FolderRepository $folderRepository,
		private readonly UserQuotas $quotas,
	)
	{
		parent::__construct($versionRepository);
	}

	#[Path('/{version}/plans')]
	#[Method('GET')]
	#[RequestParameter(name: 'version', type: 'string', in: EndpointParameter::IN_PATH)]
	public function list(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$resolved = $this->resolveUserAndVersion($request, $response);
		if ($resolved instanceof ApiResponse) {
			return $resolved;
		}
		[$user, $version] = $resolved;

		$folders = $this->folderRepository->getByUserAndVersion($user, $version);
		$plans = $this->planRepository->getByUserAndVersion($user, $version);

		return $response->writeJsonBody($this->buildTree($folders, $plans));
	}

	#[Path('/{version}/plans')]
	#[Method('POST')]
	#[RequestParameter(name: 'version', type: 'string', in: EndpointParameter::IN_PATH)]
	public function create(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$resolved = $this->resolveUserAndVersion($request, $response);
		if ($resolved instanceof ApiResponse) {
			return $resolved;
		}
		[$user, $version] = $resolved;

		$body = $this->parseBody($request);

		$name = $this->validName($response, $body['name'] ?? '');
		if ($name instanceof ApiResponse) {
			return $name;
		}

		$invalid = $this->nonScalarField($response, $body, 'id', 'data');
		if ($invalid !== null) {
			return $invalid;
		}

		$id = trim((string) ($body['id'] ?? ''));
		$data = (string) ($body['data'] ?? '{}');

		if ($id === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Field id is required');
		}

		$uuid = $this->toUuid($id);
		if ($uuid === null) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field id is not a valid UUID');
		}

		if (isset($body['folder']) && isset($body['parent'])) {
			return $this->error($response, IResponse::S400_BadRequest, 'A plan cannot have both a folder and a parent plan');
		}

		$folder = null;
		if (isset($body['folder']) && $body['folder'] !== null) {
			$folderUuid = $this->toUuid($body['folder']);
			$folder = $folderUuid !== null ? $this->folderRepository->getByUuidAndUserAndVersion($folderUuid, $user, $version) : null;
			if ($folder === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Folder not found');
			}
		}

		$parent = null;
		if (isset($body['parent']) && $body['parent'] !== null) {
			$parentUuid = $this->toUuid($body['parent']);
			$parent = $parentUuid !== null ? $this->planRepository->getByUuidAndUserAndVersion($parentUuid, $user, $version) : null;
			if ($parent === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Parent plan not found');
			}
		}

		if ($this->planRepository->countByUser($user) >= $this->quotas->plans) {
			return $this->error($response, IResponse::S403_Forbidden, 'You have reached the limit of ' . $this->quotas->plans . ' plans. Delete some plans to make room.');
		}

		$plan = new Plan();
		$plan->uuid = $uuid;
		$plan->name = $name;
		$plan->user = $user;
		$plan->version = $version;
		$plan->folder = $folder;
		$plan->parent = $parent;
		$plan->data = $data;
		// Absent means "open": the flag is younger than the clients that create plans.
		$plan->linkAccess = (bool) ($body['linkAccess'] ?? true);
		$plan->createdAt = new DateTimeImmutable();
		$plan->updatedAt = $plan->createdAt;

		try {
			$this->planRepository->save($plan);
		} catch (UniqueConstraintViolationException) {
			return $this->error($response, IResponse::S409_Conflict, 'A plan with this id already exists');
		}

		return $response->withStatus(IResponse::S201_Created)
			->writeJsonBody(PlanResponse::fromEntity($plan)->toArray());
	}

	#[Path('/{version}/plans/{uuid}')]
	#[Method('GET')]
	#[RequestParameter(name: 'version', type: 'string', in: EndpointParameter::IN_PATH)]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function get(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$plan = $this->resolvePlan($request, $response);
		if ($plan instanceof ApiResponse) {
			return $plan;
		}

		return $response->writeJsonBody(PlanResponse::fromEntity($plan)->toArray());
	}

	#[Path('/{version}/plans/{uuid}')]
	#[Method('PUT')]
	#[RequestParameter(name: 'version', type: 'string', in: EndpointParameter::IN_PATH)]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function update(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$plan = $this->resolvePlan($request, $response);
		if ($plan instanceof ApiResponse) {
			return $plan;
		}

		$body = $this->parseBody($request);

		if (!isset($body['revision'])) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field revision is required');
		}

		if ((int) $body['revision'] !== $plan->revision) {
			return $this->revisionConflict($response, 'Plan was modified by another session. Reload the plan before saving.', $plan->revision);
		}

		if (isset($body['version'])) {
			return $this->error($response, IResponse::S400_BadRequest, 'Plan version cannot be changed');
		}

		$invalid = $this->nonScalarField($response, $body, 'data');
		if ($invalid !== null) {
			return $invalid;
		}

		if (isset($body['name'])) {
			$name = $this->validName($response, $body['name']);
			if ($name instanceof ApiResponse) {
				return $name;
			}
			$plan->name = $name;
		}

		if (isset($body['data'])) {
			$plan->data = (string) $body['data'];
		}

		if (isset($body['linkAccess'])) {
			$plan->linkAccess = (bool) $body['linkAccess'];
		}

		$plan->revision++;
		$plan->updatedAt = new DateTimeImmutable();
		$this->planRepository->save($plan);

		return $response->writeJsonBody(PlanResponse::fromEntity($plan)->toArray());
	}

	#[Path('/{version}/plans/{uuid}/move')]
	#[Method('POST')]
	#[RequestParameter(name: 'version', type: 'string', in: EndpointParameter::IN_PATH)]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function move(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$plan = $this->resolvePlan($request, $response);
		if ($plan instanceof ApiResponse) {
			return $plan;
		}

		$body = $this->parseBody($request);
		$hasFolder = array_key_exists('folder', $body);
		$hasParent = array_key_exists('parent', $body);

		if ($hasFolder && $hasParent) {
			return $this->error($response, IResponse::S400_BadRequest, 'Provide either folder or parent, not both');
		}

		if (!$hasFolder && !$hasParent) {
			return $this->error($response, IResponse::S400_BadRequest, 'Provide either folder (use null for root) or parent');
		}

		if ($hasParent) {
			if ($body['parent'] === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field parent must not be null (use folder: null to move to root)');
			}
			$parentUuid = $this->toUuid($body['parent']);
			$parent = $parentUuid !== null ? $this->planRepository->getByUuidAndUserAndVersion($parentUuid, $plan->user, $plan->version) : null;
			if ($parent === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Parent plan not found');
			}
			if ($parent->id === $plan->id || $this->wouldCreateCycle($plan, $parent)) {
				return $this->error($response, IResponse::S400_BadRequest, 'Plan cannot be moved into its own subtree');
			}
			$plan->parent = $parent;
			$plan->folder = null;
		} elseif ($body['folder'] !== null) {
			$folderUuid = $this->toUuid($body['folder']);
			$folder = $folderUuid !== null ? $this->folderRepository->getByUuidAndUserAndVersion($folderUuid, $plan->user, $plan->version) : null;
			if ($folder === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Folder not found');
			}
			$plan->folder = $folder;
			$plan->parent = null;
		} else {
			$plan->folder = null;
			$plan->parent = null;
		}

		$plan->updatedAt = new DateTimeImmutable();
		$this->planRepository->save($plan);

		return $response->writeJsonBody(PlanResponse::fromEntity($plan)->toArray());
	}

	#[Path('/{version}/plans/{uuid}')]
	#[Method('DELETE')]
	#[RequestParameter(name: 'version', type: 'string', in: EndpointParameter::IN_PATH)]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function delete(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$plan = $this->resolvePlan($request, $response);
		if ($plan instanceof ApiResponse) {
			return $plan;
		}

		$this->planRepository->delete($plan);

		return $response->withStatus(IResponse::S204_NoContent);
	}

	private function resolvePlan(ApiRequest $request, ApiResponse $response): Plan|ApiResponse
	{
		$resolved = $this->resolveUserAndVersion($request, $response);
		if ($resolved instanceof ApiResponse) {
			return $resolved;
		}
		[$user, $version] = $resolved;

		$uuid = $this->getUuidParameter($request);
		$plan = $uuid !== null ? $this->planRepository->getByUuidAndUserAndVersion($uuid, $user, $version) : null;

		return $plan ?? $this->error($response, IResponse::S404_NotFound, 'Plan not found');
	}

	/**
	 * @param Folder[] $folders
	 * @param Plan[] $plans
	 * @return array<string, mixed>
	 */
	private function buildTree(array $folders, array $plans): array
	{
		$nodes = [];
		foreach ($folders as $folder) {
			$nodes[$folder->id] = [
				'id' => $folder->uuid->toString(),
				'name' => $folder->name,
				'version' => $folder->version->uuid->toString(),
				'data' => $folder->data,
				'createdAt' => $folder->createdAt->format('c'),
				'revision' => $folder->revision,
				'children' => [],
				'plans' => [],
			];
		}

		$plansByParent = [];
		$topLevel = [];
		foreach ($plans as $plan) {
			if ($plan->parent !== null) {
				$plansByParent[$plan->parent->id][] = $plan;
			} else {
				$topLevel[] = $plan;
			}
		}

		$rootPlans = [];
		foreach ($topLevel as $plan) {
			$planData = $this->buildPlanNode($plan, $plansByParent);
			if ($plan->folder !== null) {
				$nodes[$plan->folder->id]['plans'][] = $planData;
			} else {
				$rootPlans[] = $planData;
			}
		}

		$foldersByParent = [];
		foreach ($folders as $folder) {
			$foldersByParent[$folder->parent?->id ?? 0][] = $folder->id;
		}

		return [
			'folders' => $this->collectChildren($foldersByParent, $nodes, 0),
			'plans' => $rootPlans,
		];
	}

	/**
	 * @param array<int, Plan[]> $plansByParent
	 * @return array<string, mixed>
	 */
	private function buildPlanNode(Plan $plan, array $plansByParent): array
	{
		$node = PlanResponse::fromEntity($plan)->toArray();
		$node['subplans'] = array_map(
			fn (Plan $subplan): array => $this->buildPlanNode($subplan, $plansByParent),
			$plansByParent[$plan->id] ?? [],
		);
		return $node;
	}

	/**
	 * @param array<int, list<int>> $foldersByParent folder ids in list order, keyed by parent id (0 = root)
	 * @param array<int, array<string, mixed>> $nodes
	 * @return list<array<string, mixed>>
	 */
	private function collectChildren(array $foldersByParent, array $nodes, int $parentId): array
	{
		$result = [];
		foreach ($foldersByParent[$parentId] ?? [] as $folderId) {
			$node = $nodes[$folderId];
			$node['children'] = $this->collectChildren($foldersByParent, $nodes, $folderId);
			$result[] = $node;
		}
		return $result;
	}

}
