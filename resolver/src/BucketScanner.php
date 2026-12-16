<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace RecordResolver;

use RuntimeException;
use SimpleXMLElement;

/**
 * Rebuilds the index from what travels with the objects: the record ID tag.
 *
 * Lists the current objects of a bucket (ListObjectsV2) and reads each object's
 * tags (GetObjectTagging). An object tagged archiefmeta-record-id belongs to the
 * Nextcloud that uses the bucket. Speaks plain S3 with AWS Signature Version 4 and
 * needs no SDK, so it runs wherever PHP with curl runs.
 */
final class BucketScanner {
	public const TAG = 'archiefmeta-record-id';

	/** @var callable(string, string, array<string, string>): array{0: int, 1: string} */
	private $transport;

	/**
	 * @param callable(string, string, array<string, string>): array{0: int, 1: string}|null $transport (method, url, headers) => [status, body]
	 */
	public function __construct(
		private string $endpoint,
		private string $region,
		private string $accessKey,
		private string $secretKey,
		?callable $transport = null,
	) {
		$this->endpoint = rtrim($endpoint, '/');
		$this->transport = $transport ?? self::curl(...);
	}

	/**
	 * @return array<string, string> record ID => object key
	 */
	public function scan(string $bucket, ?int $now = null): array {
		$found = [];
		$token = null;
		do {
			$query = ['list-type' => '2', 'max-keys' => '1000'];
			if ($token !== null) {
				$query['continuation-token'] = $token;
			}
			$xml = $this->request('/' . $bucket, $query, $now);
			foreach ($xml->Contents ?? [] as $object) {
				$key = (string)$object->Key;
				$recordId = $this->recordIdOf($bucket, $key, $now);
				if ($recordId !== null) {
					$found[$recordId] = $key;
				}
			}
			$token = (string)$xml->IsTruncated === 'true' ? (string)$xml->NextContinuationToken : null;
		} while ($token !== null && $token !== '');
		return $found;
	}

	private function recordIdOf(string $bucket, string $key, ?int $now): ?string {
		$xml = $this->request('/' . $bucket . '/' . str_replace('%2F', '/', rawurlencode($key)), ['tagging' => ''], $now);
		foreach ($xml->TagSet->Tag ?? [] as $tag) {
			if ((string)$tag->Key === self::TAG) {
				$value = strtolower(trim((string)$tag->Value));
				return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1 ? $value : null;
			}
		}
		return null;
	}

	/**
	 * @param array<string, string> $query
	 */
	private function request(string $path, array $query, ?int $now): SimpleXMLElement {
		ksort($query);
		$canonicalQuery = implode('&', array_map(static fn (string $k, string $v): string => rawurlencode($k) . '=' . rawurlencode($v), array_keys($query), array_values($query)));
		$headers = self::sign('GET', $this->endpoint, $path, $canonicalQuery, $this->region, $this->accessKey, $this->secretKey, $now ?? time());
		[$status, $body] = ($this->transport)('GET', $this->endpoint . $path . '?' . $canonicalQuery, $headers);
		if ($status !== 200) {
			throw new RuntimeException('S3 answered HTTP ' . $status . ' for ' . $path);
		}
		$xml = simplexml_load_string($body);
		if ($xml === false) {
			throw new RuntimeException('S3 answered something that is not XML for ' . $path);
		}
		return $xml;
	}

	/**
	 * AWS Signature Version 4 headers for a request without a body.
	 *
	 * @return array<string, string>
	 */
	public static function sign(string $method, string $endpoint, string $path, string $canonicalQuery, string $region, string $accessKey, string $secretKey, int $now): array {
		$host = (string)parse_url($endpoint, PHP_URL_HOST);
		$port = parse_url($endpoint, PHP_URL_PORT);
		if ($port !== null && $port !== false) {
			$host .= ':' . $port;
		}
		$amzDate = gmdate('Ymd\THis\Z', $now);
		$date = substr($amzDate, 0, 8);
		$payloadHash = hash('sha256', '');
		$canonicalHeaders = 'host:' . $host . "\n" . 'x-amz-content-sha256:' . $payloadHash . "\n" . 'x-amz-date:' . $amzDate . "\n";
		$signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
		$canonicalRequest = implode("\n", [$method, $path, $canonicalQuery, $canonicalHeaders, $signedHeaders, $payloadHash]);
		$scope = $date . '/' . $region . '/s3/aws4_request';
		$stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);
		$key = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $region, hash_hmac('sha256', $date, 'AWS4' . $secretKey, true), true), true), true);
		$signature = hash_hmac('sha256', $stringToSign, $key);
		return [
			'Host' => $host,
			'x-amz-content-sha256' => $payloadHash,
			'x-amz-date' => $amzDate,
			'Authorization' => 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature,
		];
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{0: int, 1: string}
	 */
	private static function curl(string $method, string $url, array $headers): array {
		$handle = curl_init($url);
		curl_setopt_array($handle, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_HTTPHEADER => array_map(static fn (string $k, string $v): string => $k . ': ' . $v, array_keys($headers), array_values($headers)),
		]);
		$body = curl_exec($handle);
		$status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
		curl_close($handle);
		return [$status, is_string($body) ? $body : ''];
	}
}
