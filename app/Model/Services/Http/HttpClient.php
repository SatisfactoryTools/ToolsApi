<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\Http;

class HttpClient
{

	private const string UserAgent = 'SatisfactoryTools-API';

	/**
	 * @param array<string, string> $headers sent in this order
	 * @throws HttpTransportException
	 */
	public function send(string $method, string $url, ?string $body, array $headers, int $timeout, int $connectTimeout = 10): HttpResponse
	{
		$curlHeaders = [];
		foreach ($headers as $name => $value) {
			$curlHeaders[] = $name . ': ' . $value;
		}

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
		curl_setopt($ch, CURLOPT_USERAGENT, self::UserAgent);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
		if ($body !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}

		$response = curl_exec($ch);
		$errno = curl_errno($ch);
		$error = curl_error($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		// No curl_close(): CurlHandle frees itself, and the call is deprecated since PHP 8.5.

		if ($errno !== 0 || !is_string($response)) {
			throw new HttpTransportException((string) parse_url($url, PHP_URL_HOST), $error);
		}

		return new HttpResponse($status, $response);
	}

}
