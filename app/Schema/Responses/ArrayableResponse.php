<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Schema\Responses;

/** @template T */
abstract class ArrayableResponse extends JsonResponseBody
{

	/** @return array<T> */
	public static function fromArray(array $array): array
	{
		return array_map(
			static fn($entity) => static::fromEntity($entity),
			$array
		);
	}

	/** @param T $entity */
	abstract public static function fromEntity(object $entity): static;

}
