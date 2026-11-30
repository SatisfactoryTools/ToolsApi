<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Console;

use greeny\SatisfactoryTools\Api\Model\Entities\Version;
use greeny\SatisfactoryTools\Api\Model\Repositories\VersionRepository;
use greeny\SatisfactoryTools\Api\Model\Services\VersionDataFile;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Points official version data files at a photo map built by `map:photo`; later publishes carry it over. */
#[AsCommand(name: 'map:photo:attach', description: 'Stamps a photo map id into official version data files')]
class AttachMapPhotoCommand extends Command
{

	public function __construct(
		private readonly VersionRepository $versionRepository,
		private readonly VersionDataFile $dataFiles,
	)
	{
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('id', InputArgument::REQUIRED, 'Photo map id printed by map:photo');
		$this->addArgument('slugs', InputArgument::IS_ARRAY, 'Official version slugs to update');
		$this->addOption('all', null, InputOption::VALUE_NONE, 'Update every official version');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);

		$id = (string) $input->getArgument('id');
		if (preg_match('/^[0-9a-f]+$/', $id) !== 1 || !is_file($this->dataFiles->absolutePath('data/maps/' . $id . '/photo.json'))) {
			$io->error(sprintf('Photo map %s is not published.', $id));
			return Command::FAILURE;
		}

		$slugs = array_map('strval', (array) $input->getArgument('slugs'));
		if ($input->getOption('all')) {
			$versions = array_values(array_filter(
				$this->versionRepository->getPublic(),
				static fn (Version $version): bool => $version->slug !== null,
			));
		} elseif ($slugs === []) {
			$io->error('Pass version slugs or --all.');
			return Command::FAILURE;
		} else {
			$versions = [];
			foreach ($slugs as $slug) {
				$version = $this->versionRepository->getBySlug($slug);
				if ($version === null || $version->custom) {
					$io->error(sprintf('Official version "%s" not found.', $slug));
					return Command::FAILURE;
				}
				$versions[] = $version;
			}
		}

		try {
			foreach ($versions as $version) {
				$paths = [$version->dataPath];
				foreach ($version->builds as $build) {
					$paths[] = $build->dataPath;
				}
				foreach (array_unique($paths) as $path) {
					$data = $this->dataFiles->read($path);
					$data['metadata'] = array_replace(is_array($data['metadata'] ?? null) ? $data['metadata'] : [], ['mapPhoto' => $id]);
					$this->dataFiles->write($path, $data);
					$io->writeln(sprintf('<info>%s</info> %s', $version->slug, $path));
				}
			}
		} catch (\RuntimeException $e) {
			$io->error($e->getMessage());
			return Command::FAILURE;
		}

		$io->success(sprintf('Attached photo map %s to %d version(s).', $id, count($versions)));
		return Command::SUCCESS;
	}

}
