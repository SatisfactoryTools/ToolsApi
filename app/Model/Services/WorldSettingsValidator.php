<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services;

/** The world settings of a custom version (POST /versions `worldData`). */
class WorldSettingsValidator
{

	private const int MAX_BYTES = 65536;

	/** @return array<string, mixed>|string the known keys of the settings, or why they are refused */
	public function clean(mixed $input): array|string
	{
		if (!is_array($input)) {
			return 'Field worldData must be an object';
		}

		$clean = [];

		if (isset($input['seed'])) {
			if (!is_int($input['seed']) || $input['seed'] < -2147483648 || $input['seed'] > 2147483647) {
				return 'Field worldData.seed must be a 32-bit signed integer';
			}
			$clean['seed'] = $input['seed'];
		}

		if (isset($input['mode'])) {
			if (!in_array($input['mode'], WorldDataService::MODES, true)) {
				return 'Field worldData.mode is invalid';
			}
			$clean['mode'] = $input['mode'];
		}

		if (isset($input['purity'])) {
			if (!in_array($input['purity'], WorldDataService::PURITY_SETTINGS, true)) {
				return 'Field worldData.purity is invalid';
			}
			$clean['purity'] = $input['purity'];
		}

		if (isset($input['nodes'])) {
			if (!is_array($input['nodes'])) {
				return 'Field worldData.nodes must be an object';
			}
			$clean['nodes'] = $input['nodes'];
		}

		if (isset($input['limits'])) {
			if (!is_array($input['limits'])) {
				return 'Field worldData.limits must be an object';
			}
			$clean['limits'] = $input['limits'];
		}

		if ($clean === []) {
			return 'Field worldData must contain at least one of: seed, mode, purity, nodes, limits';
		}

		if (strlen(json_encode($clean)) > self::MAX_BYTES) {
			return 'Field worldData is too large (max ' . self::MAX_BYTES . ' bytes)';
		}

		return $clean;
	}

}
