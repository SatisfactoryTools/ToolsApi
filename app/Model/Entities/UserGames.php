<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Entities;

use Doctrine\ORM\Mapping as ORM;

/** The games loaded from save files: taken nodes, collected items and players, per game version. */
#[ORM\Entity]
class UserGames extends RevisionedDocument
{

}
