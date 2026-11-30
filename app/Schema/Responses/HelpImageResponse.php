<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Schema\Responses;

use greeny\SatisfactoryTools\Api\Model\Entities\HelpImage;

class HelpImageResponse extends JsonResponseBody
{

	public function __construct(
		public readonly string $id,
		public readonly string $fileName,
		public readonly string $path,
		public readonly string $uploadedAt,
	)
	{
	}

	public static function fromEntity(HelpImage $image): self
	{
		return new self(
			id: $image->uuid->toString(),
			fileName: $image->fileName,
			path: $image->path,
			uploadedAt: $image->uploadedAt->format('c'),
		);
	}

}
