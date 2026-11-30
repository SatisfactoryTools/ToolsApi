<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Repositories;

use greeny\SatisfactoryTools\Api\Model\Entities\UserGames;

/** @extends RevisionedDocumentRepository<UserGames> */
class UserGamesRepository extends RevisionedDocumentRepository
{

	protected function getEntityClass(): string
	{
		return UserGames::class;
	}

}
