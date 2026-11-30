<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Repositories;

use greeny\SatisfactoryTools\Api\Model\Entities\User;
use greeny\SatisfactoryTools\Api\Model\Services\Supporters\SupporterEmailHasher;
use Ramsey\Uuid\Uuid;

/** @extends BaseRepository<User> */
class UserRepository extends BaseRepository
{

	public function getByLogin(string $login): ?User
	{
		return $this->getRepository()->findOneBy(['login' => $login]);
	}

	public function getByEmail(string $email): ?User
	{
		return $this->getRepository()->findOneBy(['email' => $email]);
	}

	public function getByUuid(string $uuid): ?User
	{
		return $this->getRepository()->findOneBy(['uuid' => $uuid]);
	}

	/**
	 * @param list<string> $hashes
	 * @return list<User>
	 */
	public function findByEmailHashes(array $hashes, SupporterEmailHasher $hasher): array
	{
		return $this->findByHashedEmail($hashes, $hasher);
	}

	public function getByLoginOrUuid(string $who): ?User
	{
		return Uuid::isValid($who) ? $this->getByUuid($who) : $this->getByLogin($who);
	}

	/**
	 * Login and email are only checked for uniqueness before the insert, so concurrent sign-ups would otherwise
	 * collide on the unique index (a failed flush also closes the entity manager, so it cannot be retried).
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function withAccountLock(callable $callback): mixed
	{
		$connection = $this->entityManager->getConnection();
		$locked = (int) $connection->fetchOne("SELECT GET_LOCK('sftools-account-create', 10)") === 1;
		try {
			return $callback();
		} finally {
			if ($locked) {
				$connection->fetchOne("SELECT RELEASE_LOCK('sftools-account-create')");
			}
		}
	}

	protected function getEntityClass(): string
	{
		return User::class;
	}

}
