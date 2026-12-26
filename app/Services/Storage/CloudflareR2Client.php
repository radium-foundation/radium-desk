<?php

namespace App\Services\Storage;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudflareR2Client
{
	private const SERVICE = 's3';

	public function isConfigured(): bool
	{
		$endpoint = trim((string) config('r2.endpoint'));
		$bucket = trim((string) config('r2.bucket'));
		$accessKey = trim((string) config('r2.access_key_id'));
		$secretKey = trim((string) config('r2.secret_access_key'));

		return $endpoint !== '' && $bucket !== '' && $accessKey !== '' && $secretKey !== '';
	}

	public function putObject(string $key, string $bytes, string $contentType): void
	{
		$this->assertConfigured();

		$key = ltrim($key, '/');
		$amzDate = gmdate('Ymd\THis\Z');
		$dateStamp = substr($amzDate, 0, 8);
		$payloadHash = hash('sha256', $bytes);
		$host = $this->host();
		$canonicalUri = $this->canonicalUri($key);
		$region = $this->region();

		$headers = [
			'content-type' => $contentType,
			'host' => $host,
			'x-amz-content-sha256' => $payloadHash,
			'x-amz-date' => $amzDate,
		];

		$authorization = $this->authorizationHeader(
			method: 'PUT',
			canonicalUri: $canonicalUri,
			queryString: '',
			headers: $headers,
			signedHeaders: 'content-type;host;x-amz-content-sha256;x-amz-date',
			payloadHash: $payloadHash,
			dateStamp: $dateStamp,
			region: $region,
		);

		$url = $this->objectUrl($key);
		$response = Http::withHeaders([
			'Authorization' => $authorization,
			'Content-Type' => $contentType,
			'x-amz-content-sha256' => $payloadHash,
			'x-amz-date' => $amzDate,
		])
			->withBody($bytes, $contentType)
			->timeout(60)
			->put($url);

		if (! $response->successful()) {
			throw new RuntimeException(sprintf(
				'R2 putObject failed for key "%s": HTTP %d %s',
				$key,
				$response->status(),
				$response->body(),
			));
		}
	}

	public function deleteObject(string $key): void
	{
		$this->assertConfigured();

		$key = ltrim($key, '/');
		$amzDate = gmdate('Ymd\THis\Z');
		$dateStamp = substr($amzDate, 0, 8);
		$payloadHash = hash('sha256', '');
		$host = $this->host();
		$canonicalUri = $this->canonicalUri($key);
		$region = $this->region();

		$headers = [
			'host' => $host,
			'x-amz-content-sha256' => $payloadHash,
			'x-amz-date' => $amzDate,
		];

		$authorization = $this->authorizationHeader(
			method: 'DELETE',
			canonicalUri: $canonicalUri,
			queryString: '',
			headers: $headers,
			signedHeaders: 'host;x-amz-content-sha256;x-amz-date',
			payloadHash: $payloadHash,
			dateStamp: $dateStamp,
			region: $region,
		);

		$url = $this->objectUrl($key);
		$response = Http::withHeaders([
			'Authorization' => $authorization,
			'x-amz-content-sha256' => $payloadHash,
			'x-amz-date' => $amzDate,
		])
			->timeout(30)
			->delete($url);

		if (! $response->successful() && $response->status() !== 404) {
			throw new RuntimeException(sprintf(
				'R2 deleteObject failed for key "%s": HTTP %d %s',
				$key,
				$response->status(),
				$response->body(),
			));
		}
	}

	public function presignedGetUrl(string $key, int $ttlSeconds = 900, ?string $responseContentDisposition = null): string
	{
		$this->assertConfigured();

		$key = ltrim($key, '/');
		$ttlSeconds = max(1, $ttlSeconds);
		$amzDate = gmdate('Ymd\THis\Z');
		$dateStamp = substr($amzDate, 0, 8);
		$region = $this->region();
		$accessKey = (string) config('r2.access_key_id');
		$credentialScope = $dateStamp.'/'.$region.'/'.self::SERVICE.'/aws4_request';
		$credential = $accessKey.'/'.$credentialScope;
		$host = $this->host();
		$canonicalUri = $this->canonicalUri($key);

		$queryParams = [
			'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential' => $credential,
			'X-Amz-Date' => $amzDate,
			'X-Amz-Expires' => (string) $ttlSeconds,
			'X-Amz-SignedHeaders' => 'host',
		];

		if ($responseContentDisposition !== null && trim($responseContentDisposition) !== '') {
			$queryParams['response-content-disposition'] = $responseContentDisposition;
		}

		ksort($queryParams);
		$canonicalQueryString = $this->buildCanonicalQueryString($queryParams);
		$canonicalHeaders = 'host:'.$host."\n";
		$signedHeaders = 'host';
		$payloadHash = 'UNSIGNED-PAYLOAD';

		$canonicalRequest = implode("\n", [
			'GET',
			$canonicalUri,
			$canonicalQueryString,
			$canonicalHeaders,
			$signedHeaders,
			$payloadHash,
		]);

		$stringToSign = implode("\n", [
			'AWS4-HMAC-SHA256',
			$amzDate,
			$credentialScope,
			hash('sha256', $canonicalRequest),
		]);

		$signature = hash_hmac(
			'sha256',
			$stringToSign,
			$this->signingKey($dateStamp, $region),
		);

		$queryParams['X-Amz-Signature'] = $signature;
		ksort($queryParams);

		return $this->objectUrl($key).'?'.$this->buildCanonicalQueryString($queryParams);
	}

	private function assertConfigured(): void
	{
		if (! $this->isConfigured()) {
			throw new RuntimeException('Cloudflare R2 is not configured.');
		}
	}

	private function region(): string
	{
		return (string) config('r2.region', 'auto');
	}

	private function bucket(): string
	{
		return (string) config('r2.bucket');
	}

	private function endpointBase(): string
	{
		return rtrim((string) config('r2.endpoint'), '/');
	}

	private function host(): string
	{
		$parts = parse_url($this->endpointBase());
		if (! is_array($parts) || ! isset($parts['host'])) {
			throw new RuntimeException('Invalid R2 endpoint URL.');
		}

		$host = $parts['host'];
		if (isset($parts['port'])) {
			$host .= ':'.$parts['port'];
		}

		return $host;
	}

	private function canonicalUri(string $key): string
	{
		$segments = array_map('rawurlencode', explode('/', $this->bucket().'/'.$key));

		return '/'.implode('/', $segments);
	}

	private function objectUrl(string $key): string
	{
		$encoded = implode('/', array_map('rawurlencode', explode('/', $this->bucket().'/'.ltrim($key, '/'))));

		return $this->endpointBase().'/'.$encoded;
	}

	/**
	 * @param  array<string, string>  $headers
	 */
	private function authorizationHeader(
		string $method,
		string $canonicalUri,
		string $queryString,
		array $headers,
		string $signedHeaders,
		string $payloadHash,
		string $dateStamp,
		string $region,
	): string {
		ksort($headers);
		$canonicalHeaders = '';
		foreach ($headers as $name => $value) {
			$canonicalHeaders .= strtolower($name).':'.trim($value)."\n";
		}

		$canonicalRequest = implode("\n", [
			$method,
			$canonicalUri,
			$queryString,
			$canonicalHeaders,
			$signedHeaders,
			$payloadHash,
		]);

		$credentialScope = $dateStamp.'/'.$region.'/'.self::SERVICE.'/aws4_request';
		$stringToSign = implode("\n", [
			'AWS4-HMAC-SHA256',
			$headers['x-amz-date'],
			$credentialScope,
			hash('sha256', $canonicalRequest),
		]);

		$signature = hash_hmac(
			'sha256',
			$stringToSign,
			$this->signingKey($dateStamp, $region),
		);

		$accessKey = (string) config('r2.access_key_id');

		return sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$accessKey,
			$credentialScope,
			$signedHeaders,
			$signature,
		);
	}

	private function signingKey(string $dateStamp, string $region): string
	{
		$secret = (string) config('r2.secret_access_key');
		$kDate = hash_hmac('sha256', $dateStamp, 'AWS4'.$secret, true);
		$kRegion = hash_hmac('sha256', $region, $kDate, true);
		$kService = hash_hmac('sha256', self::SERVICE, $kRegion, true);

		return hash_hmac('sha256', 'aws4_request', $kService, true);
	}

	/**
	 * @param  array<string, string>  $params
	 */
	private function buildCanonicalQueryString(array $params): string
	{
		$pairs = [];
		foreach ($params as $key => $value) {
			$pairs[] = rawurlencode($key).'='.rawurlencode($value);
		}

		return implode('&', $pairs);
	}
}