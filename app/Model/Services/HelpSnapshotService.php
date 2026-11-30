<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

use DateTimeImmutable;
use greeny\SatisfactoryTools\Api\Model\Entities\HelpArticle;
use greeny\SatisfactoryTools\Api\Model\Repositories\HelpArticleRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\HelpCategoryRepository;
use greeny\SatisfactoryTools\Api\Utils\MarkdownSections;

class HelpSnapshotService
{

	private const string DIR = 'data/help';

	public function __construct(
		private readonly HelpArticleRepository $articleRepository,
		private readonly HelpCategoryRepository $categoryRepository,
		private readonly WwwFiles $files,
		private readonly FileLock $lock,
	)
	{
	}

	public function rebuild(): void
	{
		$this->lock->synchronized('help-snapshot', function (): void {
			$articles = $this->articleRepository->getPublished();
			$generatedAt = new DateTimeImmutable();

			$slugs = [];
			foreach ($articles as $article) {
				$slugs[] = $article->slug;
				$this->write(
					self::DIR . '/articles/' . $article->slug . '.json',
					$this->articleFile($article),
				);
			}

			$this->write(self::DIR . '/index.json', $this->manifest($articles, $generatedAt));
			$this->removeStaleArticles($slugs);
		});
	}

	/**
	 * @param HelpArticle[] $articles
	 * @return array<string, mixed>
	 */
	public function manifest(array $articles, ?DateTimeImmutable $generatedAt = null): array
	{
		$byCategory = [];
		foreach ($articles as $article) {
			$byCategory[$article->category?->slug ?? ''][] = $article->slug;
		}

		$categories = [];
		foreach ($this->categoryRepository->getAll() as $category) {
			if (($byCategory[$category->slug] ?? []) === []) {
				continue; // an empty section would be a dead end in the menu
			}
			$categories[] = [
				'id' => $category->slug,
				'name' => $category->name,
				'articles' => $byCategory[$category->slug],
			];
		}
		if (($byCategory[''] ?? []) !== []) {
			$categories[] = ['id' => '', 'name' => 'Other', 'articles' => $byCategory['']];
		}

		$entries = [];
		foreach ($articles as $article) {
			$entries[$article->slug] = $this->summary($article);
		}

		return [
			'generatedAt' => ($generatedAt ?? new DateTimeImmutable())->format('c'),
			'categories' => $categories,
			// An object even when empty: the frontend indexes it by slug.
			'articles' => (object) $entries,
		];
	}

	/** @return array<string, mixed> */
	public function articleFile(HelpArticle $article): array
	{
		return [
			'slug' => $article->slug,
			'title' => $article->title,
			'summary' => $article->summary,
			'body' => $article->body,
			'seeAlso' => array_values($article->seeAlso),
			'sections' => MarkdownSections::extract($article->body),
			'updatedAt' => $article->updatedAt->format('c'),
		];
	}

	/** @return array<string, mixed> */
	private function summary(HelpArticle $article): array
	{
		return [
			'title' => $article->title,
			'summary' => $article->summary,
			'keywords' => array_values($article->keywords),
			'topics' => (object) $article->topics,
			'sections' => MarkdownSections::extract($article->body),
			'seeAlso' => array_values($article->seeAlso),
			'category' => $article->category?->slug ?? '',
			'updatedAt' => $article->updatedAt->format('c'),
		];
	}

	/** @param string[] $keptSlugs */
	private function removeStaleArticles(array $keptSlugs): void
	{
		$kept = array_flip($keptSlugs);
		foreach (glob($this->files->path(self::DIR . '/articles') . '/*.json') ?: [] as $file) {
			if (!isset($kept[basename($file, '.json')])) {
				@unlink($file); // @ intentional
			}
		}
	}

	/** @param array<string, mixed> $data */
	private function write(string $relativePath, array $data): void
	{
		$this->files->writeJsonAtomic($relativePath, $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

}
