<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Repositories;

use greeny\SatisfactoryTools\Api\Model\Entities\Mod;
use greeny\SatisfactoryTools\Api\Model\Entities\ModVersion;
use greeny\SatisfactoryTools\Api\Model\Entities\User;
use greeny\SatisfactoryTools\Api\Model\Entities\VersionModVersion;
use Ramsey\Uuid\UuidInterface;

/** @extends BaseRepository<ModVersion> */
class ModVersionRepository extends BaseRepository
{

	public function getByUuid(UuidInterface $uuid): ?ModVersion
	{
		return $this->getRepository()->findOneBy(['uuid' => $uuid]);
	}

	public function getByUuidAndMod(UuidInterface $uuid, Mod $mod): ?ModVersion
	{
		return $this->getRepository()->findOneBy(['uuid' => $uuid, 'mod' => $mod]);
	}

	public function getByUuidPublic(UuidInterface $uuid): ?ModVersion
	{
		return $this->getRepository()->createQueryBuilder('mv')
			->join('mv.mod', 'm')
			->where('mv.uuid = :uuid')
			->andWhere('m.public = true')
			->setParameter('uuid', $uuid, 'uuid')
			->getQuery()
			->getOneOrNullResult();
	}

	public function getByUuidVisibleToUser(UuidInterface $uuid, User $user): ?ModVersion
	{
		return $this->getRepository()->createQueryBuilder('mv')
			->join('mv.mod', 'm')
			->where('mv.uuid = :uuid')
			->andWhere('m.public = true OR m.user = :user')
			->setParameter('uuid', $uuid, 'uuid')
			->setParameter('user', $user)
			->getQuery()
			->getOneOrNullResult();
	}

	public function getByModAndName(Mod $mod, string $name): ?ModVersion
	{
		return $this->getRepository()->findOneBy(['mod' => $mod, 'name' => $name]);
	}

	/**
	 * Versions of other mods that need one of these, so these cannot go away.
	 * @param ModVersion[] $modVersions
	 * @return ModVersion[]
	 */
	public function getDependents(array $modVersions): array
	{
		if ($modVersions === []) {
			return [];
		}

		return $this->getRepository()->createQueryBuilder('mv')
			->join('mv.dependencies', 'dependency')
			->where('dependency IN (:modVersions)')
			->andWhere('mv NOT IN (:modVersions)')
			->setParameter('modVersions', $modVersions)
			->getQuery()
			->getResult();
	}

	public function countByMod(Mod $mod): int
	{
		return $this->getRepository()->count(['mod' => $mod]);
	}

	/** @param ModVersion[] $modVersions */
	public function countVersionsUsing(array $modVersions): int
	{
		if ($modVersions === []) {
			return 0;
		}

		return (int) $this->entityManager->createQueryBuilder()
			->select('COUNT(DISTINCT link.version)')
			->from(VersionModVersion::class, 'link')
			->where('link.modVersion IN (:modVersions)')
			->setParameter('modVersions', $modVersions)
			->getQuery()
			->getSingleScalarResult();
	}

	protected function getEntityClass(): string
	{
		return ModVersion::class;
	}

}
