<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Meta;

use greeny\SatisfactoryTools\Api\Model\Entities\Version;
use greeny\SatisfactoryTools\Api\Model\Repositories\VersionRepository;
use greeny\SatisfactoryTools\Api\Model\Services\PlanLinkService;
use greeny\SatisfactoryTools\Api\Model\Services\ShareService;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/** Mirrors the frontend routes (sftools-frontend: src/app/RouteList.ts) - keep in sync. */
class MetaResolver
{

	public const int PATH_MAX_LENGTH = 512;

	/** Keep in sync with RouteList.ts. */
	private const array RESERVED_SEGMENTS = [
		'settings', 'about', 'create-version', 'supported-mods', 'mods', 'mod-editor', 'help', 'auth', 'account', 'shared',
		'0.8', '1.0', '1.0-ficsmas', 'production', 'codex', 'import',
	];

	/** Key => [title, description, indexable]. */
	private const array FIXED_PAGES = [
		'about' => ['About', 'Who makes Satisfactory Tools, what it can do, and where to report a bug or ask for a feature.', true],
		'create-version' => ['Create custom version', 'Make your own game version: add mods, change recipe and power costs, and set up a different world.', true],
		'supported-mods' => ['Supported mods', 'Satisfactory mods you can add to a custom game version and plan with. Suggest the mod you want next.', true],
		'mods' => ['Mods', 'Upload and manage mod data, then use the mods in your custom game versions.', false],
		'mod-editor' => ['Mod editor', 'Write the items, recipes and buildings of a mod and get the data file to upload.', true],
		'help' => ['Help', 'Guides and reference for Satisfactory Tools.', true],
		'settings' => ['Settings', null, false],
		'account' => ['Account', null, false],
		'auth' => ['Sign in', null, false],
		'auth/login' => ['Sign in', null, false],
		'auth/register' => ['Register', null, false],
		'auth/forgot-password' => ['Forgot password', null, false],
		'auth/reset-password' => ['Reset password', null, false],
	];

	private const array CODEX_SECTIONS = [
		'items' => ['Items', 'items', 'Item'],
		'recipes' => ['Recipes', 'recipes', 'Recipe'],
		'buildings' => ['Buildings', 'buildings', 'Building'],
		'schematics' => ['Schematics', 'schematics', 'Schematic'],
	];

	private const string UUID_PATTERN = '~^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$~D';

	public function __construct(
		private readonly VersionRepository $versionRepository,
		private readonly ShareService $shareService,
		private readonly PlanLinkService $planLinkService,
		private readonly HelpMetaIndex $helpMetaIndex,
		private readonly VersionMetaIndex $versionMetaIndex,
		private readonly CanonicalVersion $canonicalVersion,
		private readonly LegacyUrlRedirect $legacyUrlRedirect,
		private readonly LoggerInterface $logger,
		private readonly string $publicApiUrl,
	)
	{
	}

	public function resolve(string $path): PageMeta
	{
		try {
			// Unknown paths still render the app (its not-found page), so they must not be indexed.
			return $this->resolvePath($path) ?? $this->defaults()->notIndexed();
		} catch (Throwable $e) {
			$this->logger->error(sprintf('Could not resolve page metadata for "%s": %s', $path, $e->getMessage()), ['exception' => $e]);

			return $this->defaults();
		}
	}

	/** No canonical and no noindex: used when the page is not known to be wrong, only not resolved. */
	public function defaults(): PageMeta
	{
		return new PageMeta(MetaText::HOME_TITLE, MetaText::DEFAULT_DESCRIPTION, null, 'default');
	}

	private function resolvePath(string $path): ?PageMeta
	{
		if (strlen($path) > self::PATH_MAX_LENGTH) {
			return null;
		}

		$path = explode('#', $path, 2)[0];
		[$pathPart, $queryPart] = array_pad(explode('?', $path, 2), 2, '');
		parse_str($queryPart, $query);

		$segments = array_map(
			static fn (string $segment): string => rawurldecode($segment),
			array_values(array_filter(explode('/', $pathPart), static fn (string $segment): bool => $segment !== '')),
		);

		if ($segments === []) {
			return $this->home();
		}

		if ($this->legacyUrlRedirect->matches($segments)) {
			// Old share links are imported by the app in the browser, so they keep the client-side redirect.
			return isset($query['share']) ? $this->defaults()->notIndexed() : PageMeta::redirect($this->legacyUrlRedirect->target($segments));
		}

		return match ($segments[0]) {
			'shared' => isset($segments[1]) ? $this->share($segments[1])?->notIndexed() : null,
			'help' => $this->help(array_slice($segments, 1)),
			'auth' => $this->fixedPage(isset(self::FIXED_PAGES['auth/' . ($segments[1] ?? '')]) ? 'auth/' . $segments[1] : 'auth'),
			default => in_array($segments[0], self::RESERVED_SEGMENTS, true)
				? $this->fixedPage($segments[0])
				: $this->slugCaseRedirect($segments, $queryPart)
					?? $this->versionPage($segments, is_string($query['codex'] ?? null) ? $query['codex'] : null),
		};
	}

	/**
	 * "/LATEST-STABLE/planner" finds the version (the lookup ignores case) but is not its address: send it to the real one.
	 *
	 * @param string[] $segments
	 */
	private function slugCaseRedirect(array $segments, string $queryPart): ?PageMeta
	{
		if (Uuid::isValid($segments[0])) {
			return null;
		}
		$version = $this->versionRepository->getBySlug($segments[0]);
		if ($version === null || $version->slug === null || $version->slug === $segments[0] || strtolower($version->slug) !== strtolower($segments[0])) {
			return null;
		}
		$path = '/' . implode('/', array_map('rawurlencode', [$version->slug, ...array_slice($segments, 1)]));

		return PageMeta::redirect($queryPart === '' ? $path : $path . '?' . $queryPart);
	}

	private function home(): PageMeta
	{
		return (new PageMeta(MetaText::HOME_TITLE, MetaText::DEFAULT_DESCRIPTION, null, 'default', MetaText::HOME_HEADING))
			->indexedAs('/', $this->mainLinks());
	}

	private function fixedPage(string $key): ?PageMeta
	{
		if (!isset(self::FIXED_PAGES[$key])) {
			return null;
		}
		[$title, $description, $indexable] = self::FIXED_PAGES[$key];
		$meta = new PageMeta(MetaText::title($title), $description ?? MetaText::DEFAULT_DESCRIPTION, null, 'page', $title);

		return $indexable ? $meta->indexedAs('/' . $key, $this->mainLinks()) : $meta->notIndexed();
	}

	/** @param string[] $segments the path below /help */
	private function help(array $segments): ?PageMeta
	{
		if ($segments === []) {
			$meta = $this->fixedPage('help');
			$links = [];
			foreach ($this->helpMetaIndex->all() as $slug => $article) {
				$links[] = new PageLink('/help/' . rawurlencode($slug), $article['title']);
			}

			return $meta?->indexedAs('/help', [...$this->mainLinks(), ...$links]);
		}
		if ($segments[0] === 'editor') {
			return $this->fixedPage('help')?->notIndexed();
		}

		return count($segments) === 1 ? $this->helpArticle($segments[0]) : null;
	}

	/** @param string[] $segments */
	private function versionPage(array $segments, ?string $codexQuery): ?PageMeta
	{
		$version = $this->versionRepository->getBySlugOrUuid($segments[0]);
		if ($version === null) {
			return null;
		}

		$page = $segments[1] ?? 'planner'; // the version root redirects to the planner
		if ($page === 'codex') {
			$codexPath = $this->codexClassPath($version, array_slice($segments, 2));

			return $this->indexedVersionPage($version, $this->codex($version, $codexPath), ['codex', ...$codexPath]);
		}
		if ($page === 'map') {
			$mapPath = array_slice($segments, 2);

			return count($mapPath) <= 1 ? $this->indexedVersionPage($version, $this->map($version, $mapPath[0] ?? null), ['map', ...$mapPath]) : null;
		}
		if ($page !== 'planner' || count($segments) > 4) {
			return null;
		}
		if (($segments[2] ?? null) === 'shared') {
			return isset($segments[3]) ? $this->share($segments[3])?->notIndexed() : null;
		}
		if ($codexQuery !== null && $codexQuery !== '') {
			$codexPath = $this->codexClassPath($version, array_values(array_filter(explode('/', $codexQuery), static fn (string $segment): bool => $segment !== '')));

			// The planner with a codex panel is the codex page again: it points to the standalone one.
			return $this->indexedVersionPage($version, $this->codex($version, $codexPath), ['codex', ...$codexPath]);
		}

		$planner = new PageMeta(
			MetaText::title(sprintf(MetaText::PLANNER_TITLE, $version->name)),
			MetaText::DEFAULT_DESCRIPTION,
			null,
			'page',
			MetaText::HOME_HEADING,
		);
		if (isset($segments[2])) {
			// Plans are personal; ones the API does not know (device-only) or with link access off keep the generic title.
			return ($this->planLink($segments[2]) ?? $planner)->notIndexed();
		}

		return $this->indexedVersionPage($version, $planner, ['planner']);
	}

	/** @param string[] $segments the path below the version slug */
	private function indexedVersionPage(Version $version, ?PageMeta $meta, array $segments): ?PageMeta
	{
		if ($meta === null) {
			return null;
		}
		if ($version->custom) {
			return $meta->notIndexed();
		}

		$canonical = $this->canonicalVersion->get() ?? $version;
		if (!$this->canonicalVersion->isCanonical($version) && !$this->codexEntryExists($canonical, $segments)) {
			return $meta->notIndexed(); // e.g. an item that only exists in an older version or in FICSMAS
		}

		return $meta->indexedAs(
			CanonicalVersion::path($canonical, $this->codexPublicPath($canonical, $segments)),
			[...$this->mainLinks(), ...$this->codexLinks($canonical, $segments), ...$this->mapLinks($canonical, $segments)],
		);
	}

	private function map(Version $version, ?string $topic): ?PageMeta
	{
		if ($topic === null) {
			return new PageMeta(
				MetaText::title(sprintf('%s (%s)', MapTopicCatalog::MAP_HEADING, $version->name)),
				sprintf(MapTopicCatalog::MAP_DESCRIPTION, $version->name),
				null,
				'page',
				MapTopicCatalog::MAP_HEADING,
			);
		}

		$entry = MapTopicCatalog::topics()[$topic] ?? null;
		if ($entry === null) {
			return null;
		}
		[$heading, $description] = $entry;

		return new PageMeta(
			MetaText::title(sprintf('%s (%s)', $heading, $version->name)),
			sprintf($description, $version->name),
			null,
			'map-topic',
			$heading,
		);
	}

	/**
	 * @param string[] $segments
	 * @return list<PageLink>
	 */
	private function mapLinks(Version $version, array $segments): array
	{
		if (($segments[0] ?? null) !== 'map') {
			return [];
		}
		$links = isset($segments[1]) ? [new PageLink(CanonicalVersion::path($version, ['map']), MapTopicCatalog::MAP_HEADING)] : [];
		foreach (MapTopicCatalog::topics() as $slug => [$heading]) {
			$links[] = new PageLink(CanonicalVersion::path($version, ['map', $slug]), $heading);
		}

		return $links;
	}

	/**
	 * A codex path with the entry's slug (or class name) turned into its class name; unknown entries stay as they are.
	 * @param string[] $path below 'codex'
	 * @return string[]
	 */
	private function codexClassPath(Version $version, array $path): array
	{
		if (count($path) !== 2) {
			return $path;
		}
		$className = VersionMetaIndex::classNameOf($this->versionMetaIndex->forVersion($version), $path[0], $path[1]);

		return [$path[0], $className ?? $path[1]];
	}

	/**
	 * The readable address of a codex entry: the canonical link names it by slug.
	 * @param string[] $segments the path below the version slug
	 * @return string[]
	 */
	private function codexPublicPath(Version $version, array $segments): array
	{
		if (($segments[0] ?? null) !== 'codex' || count($segments) !== 3) {
			return $segments;
		}

		return ['codex', $segments[1], VersionMetaIndex::segmentOf($this->versionMetaIndex->forVersion($version), $segments[1], $segments[2])];
	}

	/** @param string[] $segments */
	private function codexEntryExists(Version $version, array $segments): bool
	{
		if (($segments[0] ?? null) !== 'codex' || !isset($segments[2])) {
			return true;
		}

		return isset($this->versionMetaIndex->forVersion($version)[$segments[1]][$segments[2]]);
	}

	/**
	 * Links a crawler that does not run scripts can follow from the page.
	 * @return list<PageLink>
	 */
	private function mainLinks(): array
	{
		$links = [new PageLink('/', MetaText::SITE_NAME)];
		$version = $this->canonicalVersion->get();
		if ($version !== null) {
			$links[] = new PageLink(CanonicalVersion::path($version, ['planner']), 'Production calculator');
			$links[] = new PageLink(CanonicalVersion::path($version, ['codex']), 'Codex');
			$links[] = new PageLink(CanonicalVersion::path($version, ['map']), 'Map');
		}
		$links[] = new PageLink('/supported-mods', 'Supported mods');
		$links[] = new PageLink('/help', 'Help');
		$links[] = new PageLink('/about', 'About');

		return $links;
	}

	/**
	 * @param string[] $segments
	 * @return list<PageLink>
	 */
	private function codexLinks(Version $version, array $segments): array
	{
		if (($segments[0] ?? null) !== 'codex' || count($segments) > 3) {
			return [];
		}
		$section = $segments[1] ?? null;
		if ($section === null) {
			$links = [];
			foreach (self::CODEX_SECTIONS as $key => [$title]) {
				$links[] = new PageLink(CanonicalVersion::path($version, ['codex', $key]), $title);
			}

			return $links;
		}
		if (!isset(self::CODEX_SECTIONS[$section])) {
			return [];
		}
		if (isset($segments[2])) {
			return [new PageLink(CanonicalVersion::path($version, ['codex', $section]), self::CODEX_SECTIONS[$section][0])];
		}

		$index = $this->versionMetaIndex->forVersion($version);
		$entries = $index[$section] ?? [];
		uasort($entries, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
		$links = [];
		foreach ($entries as $className => $entry) {
			$segment = VersionMetaIndex::segmentOf($index, $section, (string) $className);
			$links[] = new PageLink(CanonicalVersion::path($version, ['codex', $section, $segment]), $entry['name']);
		}

		return $links;
	}

	/** @param string[] $path */
	private function codex(Version $version, array $path): ?PageMeta
	{
		if ($path === []) {
			return new PageMeta(
				MetaText::title(sprintf('Codex (%s)', $version->name)),
				sprintf('Searchable codex of items, recipes, buildings and schematics in Satisfactory (%s).', $version->name),
				null,
				'page',
				'Codex',
			);
		}

		$section = $path[0];
		if (!isset(self::CODEX_SECTIONS[$section]) || count($path) > 2) {
			return null;
		}
		[$sectionTitle, $sectionNoun, $entityLabel] = self::CODEX_SECTIONS[$section];
		$sectionMeta = new PageMeta(
			MetaText::title(sprintf('%s - Codex (%s)', $sectionTitle, $version->name)),
			sprintf('All %s in Satisfactory (%s).', $sectionNoun, $version->name),
			null,
			'codex-section',
			$sectionTitle,
		);
		if (!isset($path[1])) {
			return $sectionMeta;
		}

		$index = $this->versionMetaIndex->forVersion($version);
		if ($index === null) {
			return $sectionMeta; // pruned custom version file: version-level metadata only
		}

		$entry = $index[$section][$path[1]] ?? null;
		if ($entry === null) {
			return null;
		}

		if ($section === 'recipes') {
			return new PageMeta(
				MetaText::title($entry['name'] . ' (recipe)'),
				MetaText::description(($entry['alternate'] ? 'Alternate recipe: ' : '') . $entry['summary']),
				$this->imageUrl($entry['icon'] ?? null),
				'codex-recipe',
				$entry['name'],
			);
		}

		return new PageMeta(
			MetaText::title($entry['name']),
			$entry['description'] !== '' ? $entry['description'] : sprintf('%s in Satisfactory (%s).', $entityLabel, $version->name),
			$this->imageUrl($entry['icon'] ?? null),
			match ($section) {
				'items' => 'codex-item',
				'buildings' => 'codex-building',
				default => 'codex-schematic',
			},
			$entry['name'],
		);
	}

	private function share(string $uuid): ?PageMeta
	{
		if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
			return null;
		}
		$share = $this->shareService->present($uuid);
		if ($share === null || !is_array($share['root'])) {
			return null;
		}

		$root = $share['root'];
		[$version, $versionName] = $this->snapshotVersion($share['version']);

		if ($share['type'] === 'folder') {
			$count = $this->countPlans($root);

			return new PageMeta(
				MetaText::title(is_string($root['name'] ?? null) ? $root['name'] : ''),
				MetaText::description(sprintf('Shared folder with %d %s for Satisfactory (%s).', $count, $count === 1 ? 'plan' : 'plans', $versionName)
					. $this->supporterNote($share['sharedBySupporter'] ?? false)),
				null,
				'share-folder',
			);
		}

		return $this->planMeta($root, $version, sprintf('Shared production plan for Satisfactory (%s).', $versionName), $share['sharedBySupporter'] ?? false, 'share-plan');
	}

	private function planLink(string $uuid): ?PageMeta
	{
		if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
			return null;
		}
		$payload = $this->planLinkService->present($uuid);
		if ($payload === null || !is_array($payload['root'])) {
			return null;
		}

		[$version, $versionName] = $this->snapshotVersion($payload['version'] ?? null);

		return $this->planMeta($payload['root'], $version, sprintf('Production plan for Satisfactory (%s).', $versionName), $payload['sharedBySupporter'] ?? false, 'plan');
	}

	/** @return array{?Version, string} the version the snapshot names, and its current name (else the one in the snapshot) */
	private function snapshotVersion(mixed $snapshot): array
	{
		$snapshot = is_array($snapshot) ? $snapshot : [];
		$version = is_string($snapshot['id'] ?? null) ? $this->versionRepository->getByUuid($snapshot['id']) : null;

		return [$version, $version?->name ?? (is_string($snapshot['name'] ?? null) ? $snapshot['name'] : '')];
	}

	/** @param array<string, mixed> $root */
	private function planMeta(array $root, ?Version $version, string $description, mixed $sharedBySupporter, string $type): PageMeta
	{
		return new PageMeta(
			MetaText::title(is_string($root['name'] ?? null) ? $root['name'] : ''),
			$this->withSupporterNote($description, $sharedBySupporter),
			$version !== null ? $this->planImage($version, $root['data'] ?? null) : null,
			$type,
		);
	}

	/** Not withSupporterNote(): the note must be part of the text MetaText::description() shortens, not appended after it. */
	private function supporterNote(mixed $sharedBySupporter): string
	{
		return $sharedBySupporter === true ? ' ' . MetaText::SUPPORTER_NOTE : '';
	}

	private function withSupporterNote(string $description, mixed $sharedBySupporter): string
	{
		return $sharedBySupporter === true ? MetaText::description($description . ' ' . MetaText::SUPPORTER_NOTE) : $description;
	}

	/** @param array<string, mixed> $folder */
	private function countPlans(array $folder): int
	{
		$count = is_array($folder['plans'] ?? null) ? count($folder['plans']) : 0;
		foreach (is_array($folder['children'] ?? null) ? $folder['children'] : [] as $child) {
			if (is_array($child)) {
				$count += $this->countPlans($child);
			}
		}

		return $count;
	}

	private function planImage(Version $version, mixed $data): ?string
	{
		$className = $this->shareService->resolvePlanIcon($data);
		if ($className === null) {
			return null;
		}
		$index = $this->versionMetaIndex->forVersion($version);

		return $this->imageUrl($index['items'][$className]['icon'] ?? $index['buildings'][$className]['icon'] ?? null);
	}

	private function helpArticle(string $slug): ?PageMeta
	{
		$article = $this->helpMetaIndex->get($slug);
		if ($article === null) {
			return null;
		}

		return (new PageMeta(
			MetaText::title($article['title'] . ' - Help'),
			$article['summary'] !== '' ? MetaText::description($article['summary']) : self::FIXED_PAGES['help'][1],
			null,
			'help-article',
			$article['title'],
		))->indexedAs('/help/' . rawurlencode($slug), $this->mainLinks());
	}

	private function imageUrl(?string $icon): ?string
	{
		return $icon !== null ? sprintf('%s/data/images/256/%s.png', rtrim($this->publicApiUrl, '/'), $icon) : null;
	}

}
