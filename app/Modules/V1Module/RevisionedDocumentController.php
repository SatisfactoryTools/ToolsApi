<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules\V1Module;

use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use greeny\SatisfactoryTools\Api\Model\Entities\RevisionedDocument;
use greeny\SatisfactoryTools\Api\Model\Repositories\RevisionedDocumentRepository;
use Nette\Http\IResponse;

/** GET/PUT of a per-user document; the routes stay on the subclasses so Apitte finds them. */
abstract class RevisionedDocumentController extends BaseV1Controller
{

	/** @param RevisionedDocumentRepository<RevisionedDocument> $repository */
	public function __construct(
		private readonly RevisionedDocumentRepository $repository,
		private readonly string $conflictMessage,
	)
	{
	}

	protected function read(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);
		if ($user === null) {
			return $this->unauthorized($response);
		}

		$document = $this->repository->getByUser($user);
		if ($document === null) {
			return $response->writeJsonBody(['data' => '{}', 'revision' => 0]);
		}

		return $this->document($response, $document);
	}

	protected function write(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->currentUser($request);
		if ($user === null) {
			return $this->unauthorized($response);
		}

		$body = $this->parseBody($request);

		if (!isset($body['revision'])) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field revision is required');
		}

		if (!isset($body['data'])) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field data is required');
		}

		$document = $this->repository->getByUser($user) ?? $this->repository->create($user);
		if ((int) $body['revision'] !== $document->revision) {
			return $this->revisionConflict($response, $this->conflictMessage, $document->revision);
		}

		$invalid = $this->nonScalarField($response, $body, 'data');
		if ($invalid !== null) {
			return $invalid;
		}

		$document->data = (string) $body['data'];
		$document->revision++;
		$this->repository->save($document);

		return $this->document($response, $document);
	}

	private function document(ApiResponse $response, RevisionedDocument $document): ApiResponse
	{
		return $response->writeJsonBody(['data' => $document->data, 'revision' => $document->revision]);
	}

}
