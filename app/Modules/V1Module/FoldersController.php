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
use greeny\SatisfactoryTools\Api\Model\Repositories\FolderRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\VersionRepository;
use greeny\SatisfactoryTools\Api\Model\Services\UserQuotas;
use greeny\SatisfactoryTools\Api\Schema\Responses\FolderResponse;
use Nette\Http\IResponse;

#[Path('/versions')]
class FoldersController extends VersionScopedController
{

	public function __construct(
		private readonly FolderRepository $folderRepository,
		VersionRepository $versionRepository,
		private readonly UserQuotas $quotas,
	)
	{
		parent::__construct($versionRepository);
	}

	#[Path('/{version}/folders')]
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

		if ($id === '' || $name === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Fields id and name are required');
		}

		$uuid = $this->toUuid($id);
		if ($uuid === null) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field id is not a valid UUID');
		}

		$parent = null;
		if (isset($body['parent']) && $body['parent'] !== null) {
			$parentUuid = $this->toUuid($body['parent']);
			$parent = $parentUuid !== null ? $this->folderRepository->getByUuidAndUserAndVersion($parentUuid, $user, $version) : null;
			if ($parent === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Parent folder not found');
			}
		}

		if ($this->folderRepository->countByUser($user) >= $this->quotas->folders) {
			return $this->error($response, IResponse::S403_Forbidden, 'You have reached the limit of ' . $this->quotas->folders . ' folders. Delete some folders to make room.');
		}

		$folder = new Folder();
		$folder->uuid = $uuid;
		$folder->name = $name;
		$folder->user = $user;
		$folder->version = $version;
		$folder->parent = $parent;
		$folder->data = $data;
		$folder->createdAt = new DateTimeImmutable();

		try {
			$this->folderRepository->save($folder);
		} catch (UniqueConstraintViolationException) {
			return $this->error($response, IResponse::S409_Conflict, 'A folder with this id already exists');
		}

		return $response->withStatus(IResponse::S201_Created)
			->writeJsonBody(FolderResponse::fromEntity($folder)->toArray());
	}

	#[Path('/{version}/folders/{uuid}')]
	#[Method('PUT')]
	#[RequestParameter(name: 'version', type: 'string', in: EndpointParameter::IN_PATH)]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function update(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$folder = $this->resolveFolder($request, $response);
		if ($folder instanceof ApiResponse) {
			return $folder;
		}

		$body = $this->parseBody($request);

		if (!isset($body['revision'])) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field revision is required');
		}

		if ((int) $body['revision'] !== $folder->revision) {
			return $this->revisionConflict($response, 'Folder was modified by another session. Reload the folder before saving.', $folder->revision);
		}

		$invalid = $this->nonScalarField($response, $body, 'data');
		if ($invalid !== null) {
			return $invalid;
		}

		if (isset($body['name'])) {
			$name = $this->validName($response, $body['name'], 'Field name must not be empty');
			if ($name instanceof ApiResponse) {
				return $name;
			}
			$folder->name = $name;
		}

		if (isset($body['data'])) {
			$folder->data = (string) $body['data'];
		}

		$folder->revision++;
		$this->folderRepository->save($folder);

		return $response->writeJsonBody(FolderResponse::fromEntity($folder)->toArray());
	}

	#[Path('/{version}/folders/{uuid}/move')]
	#[Method('POST')]
	#[RequestParameter(name: 'version', type: 'string', in: EndpointParameter::IN_PATH)]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function move(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$folder = $this->resolveFolder($request, $response);
		if ($folder instanceof ApiResponse) {
			return $folder;
		}

		$body = $this->parseBody($request);
		if (!array_key_exists('parent', $body)) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field parent is required (use null for root)');
		}

		if ($body['parent'] !== null) {
			$parentUuid = $this->toUuid($body['parent']);
			$parent = $parentUuid !== null ? $this->folderRepository->getByUuidAndUserAndVersion($parentUuid, $folder->user, $folder->version) : null;
			if ($parent === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Parent folder not found');
			}
			if ($parent->id === $folder->id || $this->wouldCreateCycle($folder, $parent)) {
				return $this->error($response, IResponse::S400_BadRequest, 'Cannot move a folder into itself or one of its descendants');
			}
			$folder->parent = $parent;
		} else {
			$folder->parent = null;
		}

		$this->folderRepository->save($folder);

		return $response->writeJsonBody(FolderResponse::fromEntity($folder)->toArray());
	}

	#[Path('/{version}/folders/{uuid}')]
	#[Method('DELETE')]
	#[RequestParameter(name: 'version', type: 'string', in: EndpointParameter::IN_PATH)]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function delete(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$folder = $this->resolveFolder($request, $response);
		if ($folder instanceof ApiResponse) {
			return $folder;
		}

		$this->folderRepository->delete($folder);

		return $response->withStatus(IResponse::S204_NoContent);
	}

	private function resolveFolder(ApiRequest $request, ApiResponse $response): Folder|ApiResponse
	{
		$resolved = $this->resolveUserAndVersion($request, $response);
		if ($resolved instanceof ApiResponse) {
			return $resolved;
		}
		[$user, $version] = $resolved;

		$uuid = $this->getUuidParameter($request);
		$folder = $uuid !== null ? $this->folderRepository->getByUuidAndUserAndVersion($uuid, $user, $version) : null;

		return $folder ?? $this->error($response, IResponse::S404_NotFound, 'Folder not found');
	}

}
