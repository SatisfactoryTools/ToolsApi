<?php declare(strict_types = 1);

use Contributte\Middlewares\Application\IApplication;
use greeny\SatisfactoryTools\Api\Bootstrap;

/* Deploys create maintenance.flag while code, cache and DB schema are being swapped. Checked before the autoloader, so it holds even while vendor/ is half-written. Mirrors the error shape of Apitte's SimpleErrorHandler and the headers of CorsMiddleware. */
if (is_file(__DIR__ . '/../maintenance.flag')) {
	// The origin allowlist lives in the config, which is not loaded here; a 503 tells a fork nothing, so any origin may read it.
	$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
	header('Vary: Origin');
	if (is_string($origin) && $origin !== '') {
		header('Access-Control-Allow-Origin: ' . $origin);
	}
	header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
	header('Access-Control-Allow-Headers: Content-Type, Authorization');
	header('Cache-Control: no-store');

	// Let preflights through, otherwise the browser hides the 503 behind a CORS error.
	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
		http_response_code(204);
		exit;
	}

	http_response_code(503);
	header('Content-Type: application/json');
	header('Retry-After: 30');
	echo json_encode([
		'status' => 'error',
		'code' => 503,
		'message' => 'The API is temporarily unavailable, a deployment is in progress. Please try again in a moment.',
	]);
	exit;
}

require __DIR__ . '/../vendor/autoload.php';

$bootstrap = new Bootstrap;
$bootstrap->bootWebApplication()
	->getByType(IApplication::class)
	->run();
