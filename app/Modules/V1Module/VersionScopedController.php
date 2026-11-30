<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules\V1Module;

use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use greeny\SatisfactoryTools\Api\Model\Entities\Folder;
use greeny\SatisfactoryTools\Api\Model\Entities\Plan;
use greeny\SatisfactoryTools\Api\Model\Entities\User;
use greeny\SatisfactoryTools\Api\Model\Entities\Version;
use greeny\SatisfactoryTools\Api\Model\Repositories\VersionRepository;
use Nette\Http\IResponse;

/** Plans and folders of the signed-in user, under /versions/{version}/. */
abstract class VersionScopedController extends BaseV1Controller
{

	public function __construct(
		private readonly VersionRepository $versionRepository,
	)
	{
	}

	/** @return array{User, Version}|ApiResponse */
	protected function resolveUserAndVersion(ApiRequest $request, ApiResponse $response): array|ApiResponse
	{
		$user = $this->currentUser($request);
		if ($user === null) {
			return $this->unauthorized($response);
		}

		// Not scoped to the user on purpose: any version is addressable by UUID.
		$uuid = $this->getUuidParameter($request, 'version');
		$version = $uuid !== null ? $this->versionRepository->getByUuid($uuid) : null;
		if ($version === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Version not found');
		}

		return [$user, $version];
	}

	protected function wouldCreateCycle(Folder|Plan $moved, Folder|Plan $newParent): bool
	{
		$current = $newParent->parent;
		while ($current !== null) {
			if ($current->id === $moved->id) {
				return true;
			}
			$current = $current->parent;
		}

		return false;
	}

}
