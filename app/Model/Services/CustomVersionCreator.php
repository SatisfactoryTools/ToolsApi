<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

use DateTimeImmutable;
use greeny\SatisfactoryTools\Api\Model\Entities\ModVersion;
use greeny\SatisfactoryTools\Api\Model\Entities\User;
use greeny\SatisfactoryTools\Api\Model\Entities\Version;
use greeny\SatisfactoryTools\Api\Model\Entities\VersionModVersion;
use greeny\SatisfactoryTools\Api\Model\Repositories\ModVersionRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\VersionRepository;
use Nette\Http\IResponse;
use Nette\Utils\Random;
use Ramsey\Uuid\Uuid;

/** POST /versions: custom versions are shared, so an identical definition returns the existing one. */
class CustomVersionCreator
{

	public const array RECIPE_COST_OPTIONS = [0.25, 0.5, 0.75, 1.0, 1.25, 1.5, 1.75, 2.0];

	public const array POWER_COST_OPTIONS = [0.25, 0.5, 0.75, 1.0, 2.0, 5.0];

	/** Official slugs are "{branch}-{build}" with branch stable or experimental, so this prefix never clashes with them. */
	public const string SLUG_PREFIX = 'custom-';

	private const int NAME_MAX_LENGTH = 100;

	private const int MODS_MAX_COUNT = 16;

	public function __construct(
		private readonly VersionRepository $versionRepository,
		private readonly ModVersionRepository $modVersionRepository,
		private readonly ModDependencyOrder $modDependencyOrder,
		private readonly CustomVersionFileService $fileService,
		private readonly WorldSettingsValidator $worldSettingsValidator,
		private readonly FileLock $lock,
		private readonly UserQuotas $quotas,
	)
	{
	}

	/**
	 * @param array<string, mixed> $body the request body
	 * @return array{Version, bool} the version, and whether it was created by this call
	 * @throws CustomVersionRefusal
	 */
	public function create(array $body, ?User $user, string $clientIp): array
	{
		$this->assertScalar($body, 'base');
		$baseId = trim((string) ($body['base'] ?? ''));
		if ($baseId === '') {
			throw new CustomVersionRefusal('Field base is required');
		}

		$baseUuid = Uuid::isValid($baseId) ? Uuid::fromString($baseId) : null;
		if ($baseUuid === null) {
			throw new CustomVersionRefusal('Field base is not a valid UUID');
		}

		$base = $this->versionRepository->getByUuid($baseUuid);
		if ($base === null) {
			throw new CustomVersionRefusal('Base version not found');
		}

		if ($base->custom) {
			throw new CustomVersionRefusal('A custom version must be based on a public version');
		}

		$recipeCost = $this->normalizeMultiplier($body['recipeCost'] ?? 1);
		$powerCost = $this->normalizeMultiplier($body['powerCost'] ?? 1);

		if ($recipeCost === null || !in_array($recipeCost, self::RECIPE_COST_OPTIONS, true)) {
			throw new CustomVersionRefusal('Field recipeCost is invalid', extra: ['allowed' => self::RECIPE_COST_OPTIONS]);
		}

		if ($powerCost === null || !in_array($powerCost, self::POWER_COST_OPTIONS, true)) {
			throw new CustomVersionRefusal('Field powerCost is invalid', extra: ['allowed' => self::POWER_COST_OPTIONS]);
		}

		$modVersions = $this->modVersions($body['mods'] ?? [], $user);

		$worldData = null;
		if (isset($body['worldData'])) {
			$worldData = $this->worldSettingsValidator->clean($body['worldData']);
			if (is_string($worldData)) {
				throw new CustomVersionRefusal($worldData);
			}
		}

		if ($recipeCost === 1.0 && $powerCost === 1.0 && $modVersions === [] && $worldData === null) {
			throw new CustomVersionRefusal('At least one modifier must differ from the default (1), a mod must be added, or world settings must be provided; otherwise the version would be identical to the base version');
		}

		$this->assertScalar($body, 'name');
		$name = trim((string) ($body['name'] ?? ''));
		if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
			throw new CustomVersionRefusal('Field name may be at most ' . self::NAME_MAX_LENGTH . ' characters long');
		}
		if ($name === '') {
			$name = $this->defaultName($base, $recipeCost, $powerCost, $modVersions, $worldData);
		}

		$definitionHash = $this->fileService->definitionHash($name, $base, $modVersions, $recipeCost, $powerCost, $worldData);
		$ipHash = hash('sha256', 'custom-version|' . $clientIp);

		// Locked so concurrent identical requests don't both miss the lookup and collide on the unique definitionHash.
		return $this->lock->synchronized(
			'definition-' . $definitionHash,
			function () use ($user, $ipHash, $base, $name, $recipeCost, $powerCost, $modVersions, $worldData, $definitionHash): array {
				$existing = $this->versionRepository->getByDefinitionHash($definitionHash);
				if ($existing !== null) {
					$changed = $this->fileService->ensureFile($existing);
					if ($user !== null && !$existing->users->contains($user)) {
						$existing->users->add($user);
						$changed = true;
					}
					if ($changed) {
						$this->versionRepository->save($existing);
					}

					return [$existing, false];
				}

				$this->assertCreationAllowed($user, $ipHash);

				$version = new Version();
				$version->uuid = Uuid::uuid4();
				$version->name = $name;
				$version->slug = $this->freeSlug();
				$version->experimental = $base->experimental;
				$version->ficsmas = $base->ficsmas;
				$version->custom = true;
				$version->baseVersion = $base;
				$version->recipeCostMultiplier = $recipeCost;
				$version->powerCostMultiplier = $powerCost;
				$version->worldData = $worldData;
				$version->definitionHash = $definitionHash;
				foreach ($modVersions as $position => $modVersion) {
					$link = new VersionModVersion();
					$link->version = $version;
					$link->modVersion = $modVersion;
					$link->position = $position;
					$version->modVersions->add($link);
				}
				if ($user !== null) {
					$version->users->add($user);
				}
				$version->createdBy = $user;
				$version->createdFromIp = $ipHash;
				$version->createdAt = new DateTimeImmutable();

				$this->fileService->ensureFile($version);
				$this->versionRepository->save($version);

				return [$version, true];
			},
		);
	}

	/**
	 * @return ModVersion[] in dependency order
	 * @throws CustomVersionRefusal
	 */
	private function modVersions(mixed $input, ?User $user): array
	{
		if (!is_array($input)) {
			throw new CustomVersionRefusal('Field mods must be an array of mod version UUIDs');
		}

		if (count($input) > self::MODS_MAX_COUNT) {
			throw new CustomVersionRefusal('Field mods may contain at most ' . self::MODS_MAX_COUNT . ' entries');
		}

		$modVersions = [];
		$seenMods = [];
		foreach ($input as $modVersionId) {
			if (!is_scalar($modVersionId)) {
				throw new CustomVersionRefusal('Field mods must be an array of mod version UUIDs');
			}
			$modVersionId = (string) $modVersionId;
			$modVersionUuid = Uuid::isValid($modVersionId) ? Uuid::fromString($modVersionId) : null;
			if ($modVersionUuid === null) {
				throw new CustomVersionRefusal('Field mods contains an invalid UUID: ' . $modVersionId);
			}

			$modVersion = $user !== null
				? $this->modVersionRepository->getByUuidVisibleToUser($modVersionUuid, $user)
				: $this->modVersionRepository->getByUuidPublic($modVersionUuid);
			if ($modVersion === null) {
				throw new CustomVersionRefusal('Mod version not found: ' . $modVersionUuid->toString());
			}

			if (isset($seenMods[$modVersion->mod->id])) {
				throw new CustomVersionRefusal('At most one version per mod may be added');
			}
			$seenMods[$modVersion->mod->id] = true;
			$modVersions[] = $modVersion;
		}

		$ordered = $this->modDependencyOrder->order($modVersions);
		if (is_string($ordered)) {
			throw new CustomVersionRefusal($ordered);
		}

		return $ordered;
	}

	/**
	 * Only new versions count: each one writes a few MB of data, while picking an existing one costs nothing.
	 * @throws CustomVersionRefusal
	 */
	private function assertCreationAllowed(?User $user, string $ipHash): void
	{
		if ($user !== null && $this->versionRepository->countCreatedBy($user) >= $this->quotas->customVersionsPerUser) {
			throw new CustomVersionRefusal(
				'You have reached the limit of ' . $this->quotas->customVersionsPerUser . ' custom versions.',
				IResponse::S403_Forbidden,
			);
		}

		$now = new DateTimeImmutable();
		$recent = $this->versionRepository->getCreationTimesFromIpSince($ipHash, $now->modify('-1 day'));
		if (count($recent) >= $this->quotas->customVersionsPerIp) {
			throw new CustomVersionRefusal(
				'Too many custom versions were created from your network today. Please try again later.',
				IResponse::S429_TooManyRequests,
				retryAfter: max(1, $recent[count($recent) - $this->quotas->customVersionsPerIp]->modify('+1 day')->getTimestamp() - $now->getTimestamp()),
			);
		}
	}

	/** The slug column has no unique index, and getBySlug() returns whichever row comes first, so a clash must never be stored. */
	private function freeSlug(): string
	{
		do {
			$slug = self::SLUG_PREFIX . Random::generate(12);
		} while ($this->versionRepository->getBySlug($slug) !== null);

		return $slug;
	}

	/**
	 * @param array<string, mixed> $body
	 * @throws CustomVersionRefusal
	 */
	private function assertScalar(array $body, string $field): void
	{
		if (isset($body[$field]) && !is_scalar($body[$field])) {
			throw new CustomVersionRefusal('Field ' . $field . ' must be a string');
		}
	}

	// The allowed multipliers are exact binary fractions, so strict float comparison is safe.
	private function normalizeMultiplier(mixed $value): ?float
	{
		if (is_int($value) || is_float($value)) {
			return (float) $value;
		}
		return null;
	}

	/**
	 * @param ModVersion[] $modVersions
	 * @param array<string, mixed>|null $worldData
	 */
	private function defaultName(Version $base, float $recipeCost, float $powerCost, array $modVersions, ?array $worldData): string
	{
		$parts = [];
		if ($recipeCost !== 1.0) {
			$parts[] = 'recipe ×' . $this->formatMultiplier($recipeCost);
		}
		if ($powerCost !== 1.0) {
			$parts[] = 'power ×' . $this->formatMultiplier($powerCost);
		}
		if ($modVersions !== []) {
			$parts[] = count($modVersions) === 1 ? '1 mod' : count($modVersions) . ' mods';
		}
		if ($worldData !== null) {
			$parts[] = isset($worldData['seed']) ? 'seed ' . $worldData['seed'] : 'custom world';
		}

		return $base->name . ' (' . implode(', ', $parts) . ')';
	}

	private function formatMultiplier(float $value): string
	{
		return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
	}

}
