<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Entities;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use greeny\SatisfactoryTools\Api\Model\Entities\Attributes\Identifier;
use greeny\SatisfactoryTools\Api\Model\Entities\Attributes\Uuid;

#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
class User
{

	use Identifier;
	use Uuid;

	#[ORM\Column(unique: true, length: 64)]
	public string $login;

	#[ORM\Column(unique: true, length: 255)]
	public string $email;

	#[ORM\Column(length: 255, nullable: true)]
	public ?string $passwordHash = null;

	#[ORM\Column(length: 50, nullable: true)]
	public ?string $displayName = null;

	#[ORM\Column]
	public bool $helpEditor = false;

	#[ORM\Column]
	public DateTimeImmutable $createdAt;

	/** Carried in access tokens; raising it refuses every token issued before, so ending all sessions does not wait for them to expire. */
	#[ORM\Column(options: ['default' => 0])]
	public int $sessionVersion = 0;

}
