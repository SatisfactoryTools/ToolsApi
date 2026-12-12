<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Account;

use Doctrine\ORM\EntityManagerInterface;
use greeny\SatisfactoryTools\Api\Model\Entities\User;
use greeny\SatisfactoryTools\Api\Model\Repositories\FolderRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\ModRepository;
use greeny\SatisfactoryTools\Api\Model\Repositories\PlanRepository;

class AccountDeletionService
{

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly PlanRepository $planRepository,
		private readonly FolderRepository $folderRepository,
		private readonly ModRepository $modRepository,
	)
	{
	}

	/**
	 * Mods can be part of other people's custom versions and have data files on disk, so their owner removes them
	 * first through the mod endpoints, which check both.
	 */
	public function blockingModCount(User $user): int
	{
		return $this->modRepository->countByUser($user);
	}

	/** Plans and folders do not cascade from their user; everything else that belongs to the account does, in the database. */
	public function delete(User $user): void
	{
		$this->entityManager->wrapInTransaction(function () use ($user): void {
			$this->planRepository->deleteAllForUser($user);
			$this->folderRepository->deleteAllForUser($user);
			$this->entityManager->createQueryBuilder()
				->delete(User::class, 'u')
				->where('u.id = :id')
				->setParameter('id', $user->id)
				->getQuery()
				->execute();
		});
		$this->entityManager->detach($user);
	}

}
