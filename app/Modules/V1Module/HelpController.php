<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Modules\V1Module;

use Apitte\Core\Annotation\Controller\Method;
use Apitte\Core\Annotation\Controller\Path;
use Apitte\Core\Annotation\Controller\RequestParameter;
use Apitte\Core\Http\ApiRequest;
use Apitte\Core\Http\ApiResponse;
use Apitte\Core\Schema\EndpointParameter;
use DateTimeImmutable;
use greeny\SatisfactoryTools\Api\Model\Entities\HelpArticle;
use greeny\SatisfactoryTools\Api\Model\Entities\HelpCategory;
use greeny\SatisfactoryTools\Api\Model\Entities\HelpImage;
use greeny\SatisfactoryTools\Api\Model\Entities\User;
use greeny\SatisfactoryTools\Api\Model\Repositories\HelpArticleRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\HelpCategoryRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\HelpImageRepository;
use greeny\SatisfactoryTools\Api\Model\Services\HelpImageStorage;
use greeny\SatisfactoryTools\Api\Model\Services\HelpSnapshotService;
use greeny\SatisfactoryTools\Api\Schema\Responses\HelpArticleResponse;
use greeny\SatisfactoryTools\Api\Schema\Responses\HelpCategoryResponse;
use greeny\SatisfactoryTools\Api\Schema\Responses\HelpImageResponse;
use Nette\Http\IResponse;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

#[Path('/help')]
class HelpController extends BaseV1Controller
{

	private const string SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

	private const string TOPIC_PATTERN = '/^[a-z0-9]+(?:[.-][a-z0-9]+)*$/';

	public function __construct(
		private readonly HelpArticleRepository $articleRepository,
		private readonly HelpCategoryRepository $categoryRepository,
		private readonly HelpImageRepository $imageRepository,
		private readonly HelpSnapshotService $snapshotService,
		private readonly HelpImageStorage $imageStorage,
	)
	{
	}

	#[Path('/')]
	#[Method('GET')]
	public function manifest(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		return $response->writeJsonBody($this->snapshotService->manifest($this->articleRepository->getPublished()));
	}

	#[Path('/article/{slug}')]
	#[Method('GET')]
	#[RequestParameter(name: 'slug', type: 'string', in: EndpointParameter::IN_PATH)]
	public function article(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$article = $this->articleRepository->getBySlug((string) $request->getParameter('slug'));
		if ($article === null || !$article->published) {
			return $this->error($response, IResponse::S404_NotFound, 'Article not found');
		}

		return $response->writeJsonBody($this->snapshotService->articleFile($article));
	}

	#[Path('/editor/articles')]
	#[Method('GET')]
	public function listArticles(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		return $response->writeJsonBody(array_map(
			static fn (HelpArticle $article): array => HelpArticleResponse::fromEntity($article, includeBody: false)->toArray(),
			$this->articleRepository->getAll(),
		));
	}

	#[Path('/editor/articles/{uuid}')]
	#[Method('GET')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function getArticle(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		$article = $this->findByUuidParameter($request, $this->articleRepository->getByUuid(...));
		if ($article === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Article not found');
		}

		return $response->writeJsonBody(HelpArticleResponse::fromEntity($article)->toArray());
	}

	#[Path('/editor/articles')]
	#[Method('POST')]
	public function createArticle(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->requireEditor($request);
		if ($user === null) {
			return $this->forbidden($response);
		}

		$body = $this->parseBody($request);
		$article = new HelpArticle();
		$article->uuid = Uuid::uuid4();
		$article->createdAt = new DateTimeImmutable();
		$article->slug = '';
		$article->title = '';

		$error = $this->fill($response, $article, $body, requireSlug: true);
		if ($error !== null) {
			return $error;
		}

		$article->author = $user;
		$article->updatedAt = new DateTimeImmutable();
		$this->articleRepository->save($article);
		$this->snapshotService->rebuild();

		return $response->withStatus(IResponse::S201_Created)
			->writeJsonBody(HelpArticleResponse::fromEntity($article)->toArray());
	}

	#[Path('/editor/articles/{uuid}')]
	#[Method('PUT')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function updateArticle(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->requireEditor($request);
		if ($user === null) {
			return $this->forbidden($response);
		}

		$article = $this->findByUuidParameter($request, $this->articleRepository->getByUuid(...));
		if ($article === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Article not found');
		}

		$error = $this->fill($response, $article, $this->parseBody($request), requireSlug: false);
		if ($error !== null) {
			return $error;
		}

		$article->author = $user;
		$article->updatedAt = new DateTimeImmutable();
		$this->articleRepository->save($article);
		$this->snapshotService->rebuild();

		return $response->writeJsonBody(HelpArticleResponse::fromEntity($article)->toArray());
	}

	#[Path('/editor/articles/{uuid}')]
	#[Method('DELETE')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function deleteArticle(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		$article = $this->findByUuidParameter($request, $this->articleRepository->getByUuid(...));
		if ($article === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Article not found');
		}

		$this->articleRepository->delete($article);
		$this->snapshotService->rebuild();

		return $response->withStatus(IResponse::S204_NoContent);
	}

	#[Path('/editor/categories')]
	#[Method('GET')]
	public function listCategories(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		return $response->writeJsonBody(array_map(
			static fn (HelpCategory $category): array => HelpCategoryResponse::fromEntity($category)->toArray(),
			$this->categoryRepository->getAll(),
		));
	}

	#[Path('/editor/categories')]
	#[Method('POST')]
	public function createCategory(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		$body = $this->parseBody($request);
		$category = new HelpCategory();
		$category->uuid = Uuid::uuid4();
		$category->slug = '';
		$category->name = '';

		$error = $this->fillCategory($response, $category, $body, requireSlug: true);
		if ($error !== null) {
			return $error;
		}

		$this->categoryRepository->save($category);
		$this->snapshotService->rebuild();

		return $response->withStatus(IResponse::S201_Created)
			->writeJsonBody(HelpCategoryResponse::fromEntity($category)->toArray());
	}

	#[Path('/editor/categories/{uuid}')]
	#[Method('PUT')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function updateCategory(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		$category = $this->findByUuidParameter($request, $this->categoryRepository->getByUuid(...));
		if ($category === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Category not found');
		}

		$error = $this->fillCategory($response, $category, $this->parseBody($request), requireSlug: false);
		if ($error !== null) {
			return $error;
		}

		$this->categoryRepository->save($category);
		$this->snapshotService->rebuild();

		return $response->writeJsonBody(HelpCategoryResponse::fromEntity($category)->toArray());
	}

	#[Path('/editor/categories/{uuid}')]
	#[Method('DELETE')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function deleteCategory(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		$category = $this->findByUuidParameter($request, $this->categoryRepository->getByUuid(...));
		if ($category === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Category not found');
		}

		$this->categoryRepository->delete($category);
		$this->snapshotService->rebuild();

		return $response->withStatus(IResponse::S204_NoContent);
	}

	#[Path('/editor/images')]
	#[Method('GET')]
	public function listImages(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		return $response->writeJsonBody(array_map(
			static fn (HelpImage $image): array => HelpImageResponse::fromEntity($image)->toArray(),
			$this->imageRepository->getAll(),
		));
	}

	#[Path('/editor/images')]
	#[Method('POST')]
	public function uploadImage(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		$user = $this->requireEditor($request);
		if ($user === null) {
			return $this->forbidden($response);
		}

		$body = $this->parseBody($request);
		$invalid = $this->nonScalarField($response, $body, 'data');
		if ($invalid !== null) {
			return $invalid;
		}
		$encoded = (string) ($body['data'] ?? '');
		$encoded = preg_replace('/^data:[^,]*,/', '', $encoded) ?? $encoded;
		$bytes = base64_decode($encoded, true);
		if ($bytes === false || $bytes === '') {
			return $this->error($response, IResponse::S400_BadRequest, 'Field data must be base64-encoded file contents');
		}
		if (strlen($bytes) > HelpImageStorage::MAX_SIZE) {
			return $this->error($response, IResponse::S400_BadRequest, 'The image is larger than ' . (HelpImageStorage::MAX_SIZE / 1024 / 1024) . ' MB');
		}

		$extension = $this->imageStorage->extensionFor($bytes);
		if ($extension === null) {
			return $this->error($response, IResponse::S400_BadRequest, 'Only PNG, JPEG, WebP and GIF images are accepted');
		}

		$image = new HelpImage();
		$image->uuid = Uuid::uuid4();
		$fileName = is_string($body['fileName'] ?? null) ? mb_substr(trim($body['fileName']), 0, 255) : '';
		$image->fileName = $fileName !== '' ? $fileName : 'image.' . $extension;
		$image->uploadedAt = new DateTimeImmutable();
		$image->user = $user;
		$image->path = $this->imageStorage->store($image->uuid, $bytes, $extension);

		$this->imageRepository->save($image);

		return $response->withStatus(IResponse::S201_Created)
			->writeJsonBody(HelpImageResponse::fromEntity($image)->toArray());
	}

	#[Path('/editor/images/{uuid}')]
	#[Method('DELETE')]
	#[RequestParameter(name: 'uuid', type: 'string', in: EndpointParameter::IN_PATH)]
	public function deleteImage(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		$image = $this->findByUuidParameter($request, $this->imageRepository->getByUuid(...));
		if ($image === null) {
			return $this->error($response, IResponse::S404_NotFound, 'Image not found');
		}

		$this->imageStorage->delete($image->path);
		$this->imageRepository->delete($image);

		return $response->withStatus(IResponse::S204_NoContent);
	}

	#[Path('/editor/publish')]
	#[Method('POST')]
	public function publish(ApiRequest $request, ApiResponse $response): ApiResponse
	{
		if ($this->requireEditor($request) === null) {
			return $this->forbidden($response);
		}

		$this->snapshotService->rebuild();

		return $response->withStatus(IResponse::S204_NoContent);
	}

	/**
	 * Everything is validated before anything is applied, so a refused request leaves the article untouched.
	 * @param array<string, mixed> $body
	 */
	private function fill(ApiResponse $response, HelpArticle $article, array $body, bool $requireSlug): ?ApiResponse
	{
		$changes = [];

		if ($requireSlug || array_key_exists('slug', $body)) {
			$slug = $this->validSlug($response, $body, $this->articleRepository->getBySlug(...), $article, 'Another article already uses this slug');
			if ($slug instanceof ApiResponse) {
				return $slug;
			}
			$changes['slug'] = $slug;
		}

		if ($requireSlug || array_key_exists('title', $body)) {
			$invalid = $this->nonScalarField($response, $body, 'title');
			if ($invalid !== null) {
				return $invalid;
			}
			$title = trim((string) ($body['title'] ?? ''));
			if ($title === '' || strlen($title) > 200) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field title is required');
			}
			$changes['title'] = $title;
		}

		if (array_key_exists('summary', $body)) {
			$invalid = $this->nonScalarField($response, $body, 'summary');
			if ($invalid !== null) {
				return $invalid;
			}
			$summary = trim((string) $body['summary']);
			if (strlen($summary) > 500) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field summary is too long');
			}
			$changes['summary'] = $summary;
		}

		if (array_key_exists('body', $body)) {
			$invalid = $this->nonScalarField($response, $body, 'body');
			if ($invalid !== null) {
				return $invalid;
			}
			$changes['body'] = (string) $body['body'];
		}

		if (array_key_exists('keywords', $body)) {
			$keywords = $this->stringList($body['keywords']);
			if ($keywords === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field keywords must be a list of strings');
			}
			$changes['keywords'] = $keywords;
		}

		if (array_key_exists('seeAlso', $body)) {
			$seeAlso = $this->stringList($body['seeAlso']);
			if ($seeAlso === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field seeAlso must be a list of article slugs');
			}
			// Unknown slugs are allowed: the target article may not be written yet.
			$changes['seeAlso'] = $seeAlso;
		}

		if (array_key_exists('topics', $body)) {
			$topics = $this->topicMap($body['topics']);
			if ($topics === null) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field topics must map topic ids to anchors');
			}
			$claimed = $this->claimedTopic($topics, $article);
			if ($claimed !== null) {
				return $this->error($response, IResponse::S409_Conflict, sprintf('Topic %s is already answered by another article', $claimed));
			}
			$changes['topics'] = $topics;
		}

		if (array_key_exists('category', $body)) {
			if ($body['category'] === null || $body['category'] === '') {
				$changes['category'] = null;
			} else {
				$categoryUuid = $this->toUuid($body['category']);
				$category = $categoryUuid !== null ? $this->categoryRepository->getByUuid($categoryUuid) : null;
				if ($category === null) {
					return $this->error($response, IResponse::S400_BadRequest, 'Category not found');
				}
				$changes['category'] = $category;
			}
		}

		if (array_key_exists('position', $body)) {
			$changes['position'] = (int) $body['position'];
		}

		if (array_key_exists('published', $body)) {
			$changes['published'] = (bool) $body['published'];
		}

		foreach ($changes as $property => $value) {
			$article->$property = $value;
		}

		return null;
	}

	/** @param array<string, mixed> $body */
	private function fillCategory(ApiResponse $response, HelpCategory $category, array $body, bool $requireSlug): ?ApiResponse
	{
		$changes = [];

		if ($requireSlug || array_key_exists('slug', $body)) {
			$slug = $this->validSlug($response, $body, $this->categoryRepository->getBySlug(...), $category, 'Another category already uses this slug');
			if ($slug instanceof ApiResponse) {
				return $slug;
			}
			$changes['slug'] = $slug;
		}

		if ($requireSlug || array_key_exists('name', $body)) {
			$invalid = $this->nonScalarField($response, $body, 'name');
			if ($invalid !== null) {
				return $invalid;
			}
			$name = trim((string) ($body['name'] ?? ''));
			if ($name === '' || strlen($name) > 200) {
				return $this->error($response, IResponse::S400_BadRequest, 'Field name is required');
			}
			$changes['name'] = $name;
		}

		if (array_key_exists('position', $body)) {
			$changes['position'] = (int) $body['position'];
		}

		foreach ($changes as $property => $value) {
			$category->$property = $value;
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $body
	 * @param callable(string): (HelpArticle|HelpCategory|null) $findBySlug
	 */
	private function validSlug(ApiResponse $response, array $body, callable $findBySlug, HelpArticle|HelpCategory $entity, string $takenMessage): string|ApiResponse
	{
		$invalid = $this->nonScalarField($response, $body, 'slug');
		if ($invalid !== null) {
			return $invalid;
		}
		$slug = strtolower(trim((string) ($body['slug'] ?? '')));
		if (preg_match(self::SLUG_PATTERN, $slug) !== 1 || strlen($slug) > 100) {
			return $this->error($response, IResponse::S400_BadRequest, 'Field slug must be lowercase words separated by dashes');
		}
		$existing = $findBySlug($slug);
		if ($existing !== null && $existing !== $entity) {
			return $this->error($response, IResponse::S409_Conflict, $takenMessage);
		}

		return $slug;
	}

	/**
	 * @template T of object
	 * @param callable(UuidInterface): (T|null) $findByUuid
	 * @return T|null
	 */
	private function findByUuidParameter(ApiRequest $request, callable $findByUuid): ?object
	{
		$uuid = $this->getUuidParameter($request);

		return $uuid !== null ? $findByUuid($uuid) : null;
	}

	/** @param array<string, string> $topics */
	private function claimedTopic(array $topics, HelpArticle $article): ?string
	{
		foreach ($this->articleRepository->getAll() as $other) {
			if ($other === $article) {
				continue;
			}
			foreach (array_keys($topics) as $topic) {
				if (array_key_exists($topic, $other->topics)) {
					return $topic;
				}
			}
		}

		return null;
	}

	/** @return string[]|null */
	private function stringList(mixed $value): ?array
	{
		if (!is_array($value)) {
			return null;
		}

		$list = [];
		foreach ($value as $item) {
			if (!is_string($item)) {
				return null;
			}
			$item = trim($item);
			if ($item !== '') {
				$list[] = $item;
			}
		}

		return array_values(array_unique($list));
	}

	/** @return array<string, string>|null */
	private function topicMap(mixed $value): ?array
	{
		if (!is_array($value)) {
			return null;
		}

		$topics = [];
		foreach ($value as $topic => $anchor) {
			if (!is_string($topic) || !is_string($anchor) || preg_match(self::TOPIC_PATTERN, $topic) !== 1) {
				return null;
			}
			$topics[$topic] = ltrim(trim($anchor), '#');
		}

		return $topics;
	}

	private function requireEditor(ApiRequest $request): ?User
	{
		$user = $this->currentUser($request);
		return $user !== null && $user->helpEditor ? $user : null;
	}

	// Deliberately 403 for signed-out users too: the editor is not advertised.
	private function forbidden(ApiResponse $response): ApiResponse
	{
		return $this->error($response, IResponse::S403_Forbidden, 'Forbidden');
	}

}
