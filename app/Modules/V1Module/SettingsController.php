<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules\V1Module;

use Apitte\Core\Annotation\Controller\Method;
use Apitte\Core\Annotation\Controller\Path;
use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use greeny\SatisfactoryTools\Api\Model\Repositories\UserSettingsRepository;

#[Path('/settings')]
class SettingsController extends RevisionedDocumentController
{

	public function __construct(UserSettingsRepository $settingsRepository)
	{
		parent::__construct($settingsRepository, 'Settings were saved by another session. Reload before saving.');
	}

	#[Path('/')]
	#[Method('GET')]
	public function get(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		return $this->read($request, $response);
	}

	#[Path('/')]
	#[Method('PUT')]
	public function update(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		return $this->write($request, $response);
	}

}
