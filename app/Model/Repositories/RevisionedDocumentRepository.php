<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Repositories;

use greeny\SatisfactoryTools\Api\Model\Entities\RevisionedDocument;
use greeny\SatisfactoryTools\Api\Model\Entities\User;

/**
 * @template T of RevisionedDocument
 * @extends BaseRepository<T>
 */
abstract class RevisionedDocumentRepository extends BaseRepository
{

	/** @return T|null */
	public function getByUser(User $user): ?RevisionedDocument
	{
		return $this->getRepository()->findOneBy(['user' => $user]);
	}

	/** @return T */
	public function create(User $user): RevisionedDocument
	{
		$class = $this->getEntityClass();
		$document = new $class();
		$document->user = $user;

		return $document;
	}

}
