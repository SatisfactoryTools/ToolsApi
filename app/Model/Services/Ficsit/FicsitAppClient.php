<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Ficsit;

use greeny\SatisfactoryTools\Api\Model\Services\Http\HttpClient;
use greeny\SatisfactoryTools\Api\Model\Services\Http\HttpTransportException;

/** Anonymous GraphQL API of ficsit.app (Satisfactory Mod Repository). */
class FicsitAppClient
{

	private const string API_URL = 'https://api.ficsit.app/v2/query';
	private const string NOT_FOUND_MESSAGE = 'mod not found';

	/** Matches a mod page link and captures its reference (or ficsit.app id), e.g. https://ficsit.app/mod/RocketFuelRebalancePatch. */
	private const string LINK_PATTERN = '~^(?:https?://)?(?:www\.)?ficsit\.app/mod/([A-Za-z0-9_]{1,64})/?(?:[/?#].*)?$~Di';

	public function __construct(
		private readonly HttpClient $http,
	)
	{
	}

	public static function parseLink(string $link): ?string
	{
		return preg_match(self::LINK_PATTERN, trim($link), $matches) === 1 ? $matches[1] : null;
	}

	/** @throws FicsitAppException when ficsit.app cannot be reached or answers with something unexpected */
	public function findMod(string $idOrReference): ?FicsitMod
	{
		$json = $this->query(
			'query($ref: String!) { getModByIdOrReference(modIdOrReference: $ref) { id name mod_reference short_description logo } }',
			['ref' => $idOrReference],
		);

		$mod = $json['data']['getModByIdOrReference'] ?? null;
		if (!is_array($mod)) {
			$message = (string) ($json['errors'][0]['message'] ?? '');
			if ($message === '' || str_contains($message, self::NOT_FOUND_MESSAGE)) {
				return null;
			}
			throw new FicsitAppException('ficsit.app: ' . $message);
		}

		return new FicsitMod(
			id: (string) $mod['id'],
			reference: (string) $mod['mod_reference'],
			name: (string) $mod['name'],
			shortDescription: is_string($mod['short_description'] ?? null) && $mod['short_description'] !== '' ? $mod['short_description'] : null,
			logo: is_string($mod['logo'] ?? null) && str_starts_with($mod['logo'], 'https://') ? $mod['logo'] : null,
		);
	}

	/**
	 * @param array<string, mixed> $variables
	 * @return array<string, mixed>
	 */
	private function query(string $query, array $variables): array
	{
		try {
			$response = $this->http->send(
				'POST',
				self::API_URL,
				json_encode(['query' => $query, 'variables' => $variables], JSON_THROW_ON_ERROR),
				['Content-Type' => 'application/json', 'Accept' => 'application/json'],
				timeout: 10,
				connectTimeout: 5,
			);
		} catch (HttpTransportException $e) {
			throw new FicsitAppException('Could not reach ficsit.app: ' . $e->reason);
		}

		return $response->json() ?? throw new FicsitAppException('ficsit.app returned invalid JSON.');
	}

}
