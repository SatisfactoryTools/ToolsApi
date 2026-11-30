<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Console;

use greeny\SatisfactoryTools\Api\Model\Services\MapPhoto\MapPhotoBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Publishes the FICSIT Atlas photo map (https://ficsit-atlas.com/downloads/high-resolution/v1.0/): pass its
 * .pmtiles downloads, files or URLs, e.g. the 16 and 8 cm ones (4 cm is 5 GB more for little gain). URLs are read in one pass, so nothing is
 * downloaded twice. Then `map:photo:attach <id>` points versions at it.
 */
#[AsCommand(name: 'map:photo', description: 'Builds the photo map tile set from FICSIT Atlas .pmtiles archives')]
class MapPhotoCommand extends Command
{

	public function __construct(
		private readonly MapPhotoBuilder $builder,
	)
	{
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument('sources', InputArgument::IS_ARRAY | InputArgument::REQUIRED, '.pmtiles files or URLs');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		try {
			$id = $this->builder->build(
				array_values(array_map('strval', (array) $input->getArgument('sources'))),
				static fn (string $message) => $io->writeln($message),
			);
		} catch (\RuntimeException $e) {
			$io->error($e->getMessage());
			return Command::FAILURE;
		}

		$io->success(sprintf('Built photo map %s. Attach it with: bin/console map:photo:attach %s --all', $id, $id));
		return Command::SUCCESS;
	}

}
