<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Dependency-free tests: php tests/run.php. Exit code 0 when every test passes.

require __DIR__ . '/../src/autoload.php';

use RecordResolver\App;
use RecordResolver\BucketScanner;
use RecordResolver\Index;

$failures = 0;
$count = 0;

function check(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function test(string $name, callable $body): void {
	global $failures, $count;
	$count++;
	try {
		$body();
		echo "ok   $name\n";
	} catch (Throwable $e) {
		$failures++;
		echo "FAIL $name: {$e->getMessage()}\n";
	}
}

const RID = '01a27f81-c450-7538-98e1-238f6111a58a';
const NC = 'https://cloud.example.org';

function app(array $allowed = []): App {
	return new App(new Index('sqlite::memory:'), 'secret-token', $allowed);
}

function feed(App $app, array $records, string $token = 'secret-token', string $nextcloud = NC): array {
	return $app->handle('POST', '/api/records', ['authorization' => 'Bearer ' . $token], json_encode(['nextcloud' => $nextcloud, 'records' => $records]), 1000);
}

test('health answers with the record count', function (): void {
	[$status, , $body] = app()->handle('GET', '/health');
	check($status === 200 && json_decode($body, true)['records'] === 0, $body);
});

test('a fed record redirects to its Nextcloud', function (): void {
	$app = app();
	[$status, , $body] = feed($app, [['recordId' => strtoupper(RID), 'state' => 'linked']]);
	check($status === 200 && json_decode($body, true)['stored'] === 1, "feed $status $body");
	[$status, $headers] = $app->handle('GET', '/r/' . RID);
	check($status === 302, "status $status");
	check($headers['Location'] === NC . '/index.php/apps/archiefmeta/r/' . RID, $headers['Location']);
});

test('the record ID is matched without regard to case', function (): void {
	$app = app();
	feed($app, [['recordId' => RID, 'state' => 'linked']]);
	check($app->handle('GET', '/r/' . strtoupper(RID))[0] === 302, 'upper case not resolved');
});

test('an unknown record is 404 and a malformed one too', function (): void {
	$app = app();
	check($app->handle('GET', '/r/' . RID)[0] === 404, 'unknown');
	check($app->handle('GET', '/r/not-a-record')[0] === 404, 'malformed');
});

test('a record no file holds any more is 410', function (): void {
	$app = app();
	feed($app, [['recordId' => RID, 'state' => 'missing']]);
	check($app->handle('GET', '/r/' . RID)[0] === 410, 'missing should be gone');
});

test('a later feed moves the record to another Nextcloud', function (): void {
	$app = app();
	feed($app, [['recordId' => RID, 'state' => 'linked']]);
	feed($app, [['recordId' => RID, 'state' => 'linked']], 'secret-token', 'https://other.example.org/');
	check($app->handle('GET', '/r/' . RID)[1]['Location'] === 'https://other.example.org/index.php/apps/archiefmeta/r/' . RID, 'not moved');
});

test('feeding needs the token', function (): void {
	$app = app();
	check(feed($app, [['recordId' => RID, 'state' => 'linked']], 'wrong')[0] === 401, 'wrong token accepted');
	check($app->handle('POST', '/api/records', [], '{}')[0] === 401, 'no token accepted');
	check((new App(new Index('sqlite::memory:'), ''))->handle('POST', '/api/records', ['authorization' => 'Bearer '], '{}')[0] === 401, 'empty token accepted');
});

test('feeding validates its input', function (): void {
	$app = app();
	check($app->handle('POST', '/api/records', ['authorization' => 'Bearer secret-token'], 'nope')[0] === 400, 'not JSON');
	check(feed($app, [['recordId' => 'x', 'state' => 'linked']])[0] === 400, 'bad ID');
	check(feed($app, [['recordId' => RID, 'state' => 'Linked; drop']])[0] === 400, 'bad state');
	check(feed($app, [], 'secret-token', 'javascript:alert(1)')[0] === 400, 'bad URL');
	check($app->handle('GET', '/api/records')[0] === 405, 'GET on the feed');
});

test('an allow-list limits which Nextcloud may feed', function (): void {
	$app = app([NC]);
	check(feed($app, [['recordId' => RID, 'state' => 'linked']], 'secret-token', 'https://evil.example')[0] === 403, 'other Nextcloud accepted');
	check(feed($app, [['recordId' => RID, 'state' => 'linked']])[0] === 200, 'allowed Nextcloud refused');
});

test('other paths are 404', function (): void {
	check(app()->handle('GET', '/files/secret.pdf')[0] === 404, 'served something');
});

test('Signature Version 4 matches the AWS documentation example', function (): void {
	// "GET Bucket Lifecycle" example of the AWS S3 Signature Version 4 documentation.
	$headers = BucketScanner::sign('GET', 'https://examplebucket.s3.amazonaws.com', '/', 'lifecycle=', 'us-east-1', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', gmmktime(0, 0, 0, 5, 24, 2013));
	check(str_ends_with($headers['Authorization'], 'Signature=fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543'), $headers['Authorization']);
	check($headers['x-amz-date'] === '20130524T000000Z', $headers['x-amz-date']);
});

test('the bucket scan finds tagged objects across pages', function (): void {
	$calls = [];
	$transport = function (string $method, string $url, array $headers) use (&$calls): array {
		$calls[] = $url;
		check(isset($headers['Authorization']), 'unsigned request');
		if (str_contains($url, 'tagging=')) {
			$tags = str_contains($url, '/a.pdf?') ? '<Tag><Key>other</Key><Value>x</Value></Tag><Tag><Key>archiefmeta-record-id</Key><Value>' . strtoupper(RID) . '</Value></Tag>' : '';
			return [200, '<Tagging><TagSet>' . $tags . '</TagSet></Tagging>'];
		}
		if (!str_contains($url, 'continuation-token=')) {
			return [200, '<ListBucketResult><Contents><Key>a.pdf</Key></Contents><IsTruncated>true</IsTruncated><NextContinuationToken>t2</NextContinuationToken></ListBucketResult>'];
		}
		return [200, '<ListBucketResult><Contents><Key>dir/b c.pdf</Key></Contents><IsTruncated>false</IsTruncated></ListBucketResult>'];
	};
	$found = (new BucketScanner('http://127.0.0.1:9000', 'us-east-1', 'k', 's', $transport))->scan('archive', 1000);
	check($found === [RID => 'a.pdf'], json_encode($found));
	check(in_array('http://127.0.0.1:9000/archive/dir/b%20c.pdf?tagging=', $calls, true), implode(' ', $calls));
});

test('an S3 error stops the scan', function (): void {
	try {
		(new BucketScanner('http://127.0.0.1:9000', 'us-east-1', 'k', 's', static fn (): array => [403, '<Error/>']))->scan('archive');
	} catch (RuntimeException $e) {
		check(str_contains($e->getMessage(), '403'), $e->getMessage());
		return;
	}
	check(false, 'no exception');
});

test('the index keeps records across connections', function (): void {
	$file = sys_get_temp_dir() . '/resolver-test-' . getmypid() . '.sqlite';
	@unlink($file);
	(new Index('sqlite:' . $file))->store(NC, [['recordId' => RID, 'state' => 'linked']], 'feed', 1);
	$index = new Index('sqlite:' . $file);
	check($index->find(RID)['nextcloud'] === NC && $index->count() === 1, 'not kept');
	$index->clear();
	check($index->count() === 0, 'not cleared');
	unlink($file);
});

echo "\n$count tests, $failures failed\n";
exit($failures === 0 ? 0 : 1);
