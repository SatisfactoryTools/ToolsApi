<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Repositories;

use greeny\SatisfactoryTools\Api\Model\Entities\UserSettings;

/** @extends RevisionedDocumentRepository<UserSettings> */
class UserSettingsRepository extends RevisionedDocumentRepository
{

	protected function getEntityClass(): string
	{
		return UserSettings::class;
	}

}
