<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Repositories;

use greeny\SatisfactoryTools\Api\Model\Entities\Mod;
use greeny\SatisfactoryTools\Api\Model\Entities\User;
use Ramsey\Uuid\UuidInterface;

/** @extends BaseRepository<Mod> */
class ModRepository extends BaseRepository
{

	/** @return Mod[] */
	public function getPublic(): array
	{
		return $this->getRepository()->findBy(['public' => true]);
	}

	/** @return Mod[] */
	public function getVisibleToUser(User $user): array
	{
		return $this->getRepository()->createQueryBuilder('m')
			->where('m.public = true')
			->orWhere('m.user = :user')
			->setParameter('user', $user)
			->getQuery()
			->getResult();
	}

	public function getByUuidVisibleToUser(UuidInterface $uuid, User $user): ?Mod
	{
		return $this->getRepository()->createQueryBuilder('m')
			->where('m.uuid = :uuid')
			->andWhere('m.public = true OR m.user = :user')
			->setParameter('uuid', $uuid, 'uuid')
			->setParameter('user', $user)
			->getQuery()
			->getOneOrNullResult();
	}

	public function getByUuidAndOwner(UuidInterface $uuid, User $user): ?Mod
	{
		return $this->getRepository()->findOneBy(['uuid' => $uuid, 'user' => $user]);
	}

	public function getByUuid(UuidInterface $uuid): ?Mod
	{
		return $this->getRepository()->findOneBy(['uuid' => $uuid]);
	}

	public function getByReferenceAndOwner(string $reference, User $user): ?Mod
	{
		return $this->getRepository()->findOneBy(['reference' => $reference, 'user' => $user]);
	}

	public function countByUser(User $user): int
	{
		return $this->getRepository()->count(['user' => $user]);
	}

	protected function getEntityClass(): string
	{
		return Mod::class;
	}

}
