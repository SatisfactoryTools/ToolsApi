<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Repositories;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use greeny\SatisfactoryTools\Api\Model\Services\Supporters\SupporterEmailHasher;
use InvalidArgumentException;

/** @template T of object */
abstract class BaseRepository
{

	protected EntityManagerInterface $entityManager;

	public function __construct(EntityManagerInterface $entityManager)
	{
		$this->entityManager = $entityManager;
	}

	/** @param T $entity */
	public function save(object $entity, bool $flush = true): void
	{
		$this->checkOwnership($entity);

		$this->entityManager->persist($entity);
		if ($flush) {
			$this->entityManager->flush();
		}
	}

	public function flush(): void
	{
		$this->entityManager->flush();
	}

	/** @param T $entity */
	public function delete(object $entity, bool $flush = true): void
	{
		$this->checkOwnership($entity);

		$this->entityManager->remove($entity);
		if ($flush) {
			$this->entityManager->flush();
		}
	}

	/**
	 * For entities with an `email` field. Hashed in PHP rather than with SQL SHA2(): MySQL's LOWER() folds case differently from mb_strtolower().
	 * @param list<string> $hashes
	 * @return list<T>
	 */
	protected function findByHashedEmail(array $hashes, SupporterEmailHasher $hasher): array
	{
		if ($hashes === []) {
			return [];
		}

		$wanted = array_flip($hashes);
		$ids = [];
		$rows = $this->getRepository()->createQueryBuilder('e')
			->select('e.id, e.email')
			->where('e.email IS NOT NULL')
			->getQuery()
			->toIterable();
		foreach ($rows as $row) {
			if (isset($wanted[$hasher->hash((string) $row['email'])])) {
				$ids[] = (int) $row['id'];
			}
		}

		return $ids === [] ? [] : $this->getRepository()->findBy(['id' => $ids]);
	}

	/** @return EntityRepository<T> */
	protected function getRepository(): EntityRepository
	{
		return $this->entityManager->getRepository($this->getEntityClass());
	}

	protected function checkOwnership(object $entity): void
	{
		$className = $this->getEntityClass();

		if (!($entity instanceof $className)) {
			throw new InvalidArgumentException('Entity ' . get_class($entity) . ' does not belong to ' . get_class($this));
		}
	}

	/** @return class-string<T> */
	abstract protected function getEntityClass(): string;

}
