<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Meta;

use greeny\SatisfactoryTools\Api\Model\Entities\Version;
use greeny\SatisfactoryTools\Api\Model\Repositories\VersionRepository;

/** Server-side twin of the app's LegacyUrlRedirectComponent, so search engines see a permanent redirect. */
class LegacyUrlRedirect
{

	/** Old-site URL shapes, mirrored from RouteList.ts and LegacyUrlRedirectComponent. */
	public const array VERSIONS = ['0.8', '1.0', '1.0-ficsmas'];
	private const array FIRST_SEGMENTS = [...self::VERSIONS, 'production', 'codex', 'items'];
	private const array CODEX_SECTIONS = ['items', 'buildings', 'schematics'];

	public function __construct(
		private readonly VersionRepository $versionRepository,
		private readonly VersionMetaIndex $versionMetaIndex,
		private readonly CanonicalVersion $canonicalVersion,
	)
	{
	}

	/** @param non-empty-list<string> $segments */
	public function matches(array $segments): bool
	{
		return in_array($segments[0], self::FIRST_SEGMENTS, true);
	}

	/**
	 * The path the old URL now lives at.
	 * @param non-empty-list<string> $segments
	 */
	public function target(array $segments): string
	{
		$oldVersion = in_array($segments[0], self::VERSIONS, true) ? $segments[0] : null;
		$path = $oldVersion === null ? $segments : array_slice($segments, 1);
		$version = $this->versionRepository->getLatestOfficial(false, $oldVersion === '1.0-ficsmas') ?? $this->canonicalVersion->get();
		if ($version === null) {
			return '/';
		}

		return match ($path[0] ?? null) {
			null => '/',
			'codex' => $this->codexTarget($version, $path[1] ?? null, $path[2] ?? null),
			'items' => $this->codexTarget($version, 'items', $path[1] ?? null),
			default => CanonicalVersion::path($version, ['planner']),
		};
	}

	private function codexTarget(Version $version, ?string $section, ?string $entrySlug): string
	{
		if ($section === null || !in_array($section, self::CODEX_SECTIONS, true)) {
			return CanonicalVersion::path($version, ['codex']);
		}
		if ($entrySlug !== null) {
			$index = $this->versionMetaIndex->forVersion($version);
			foreach ($index[$section] ?? [] as $className => $entry) {
				if (self::webalize($entry['name']) === $entrySlug) {
					return CanonicalVersion::path($version, ['codex', $section, VersionMetaIndex::segmentOf($index, $section, (string) $className)]);
				}
			}
		}

		return CanonicalVersion::path($version, ['codex', $section]);
	}

	/** The old site's slug rule, as LegacyUrlRedirectComponent replicates it. */
	private static function webalize(string $name): string
	{
		return mb_strtolower(str_replace(['™', ':'], '', (string) preg_replace('~[\s|.]+~u', '-', $name)));
	}

}
