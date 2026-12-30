<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Retention;

use Aws\S3\S3Client;
use Aws\S3\S3ClientInterface;
use OCA\ArchiefMeta\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Builds the S3 client of the separate storage account that may bypass GOVERNANCE
 * retention. The admin configures it; it is never the account Nextcloud uses for
 * normal file access, and it is used only to carry out a registered destruction.
 *
 *   occ config:app:set archiefmeta destruction_s3_endpoint --value=https://s3.example
 *   occ config:app:set archiefmeta destruction_s3_region   --value=us-east-1
 *   occ config:app:set archiefmeta destruction_s3_key      --value=...
 *   occ config:app:set archiefmeta destruction_s3_secret   --value=... --sensitive
 *   occ config:app:set archiefmeta destruction_s3_path_style --value=1 --type=boolean
 */
class DestructionClientFactory {
	public const KEY_ENDPOINT = 'destruction_s3_endpoint';
	public const KEY_REGION = 'destruction_s3_region';
	public const KEY_ACCESS_KEY = 'destruction_s3_key';
	public const KEY_SECRET = 'destruction_s3_secret';
	public const KEY_PATH_STYLE = 'destruction_s3_path_style';

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function configured(): bool {
		return $this->value(self::KEY_ACCESS_KEY) !== '' && $this->value(self::KEY_SECRET) !== '';
	}

	public function create(): ?S3ClientInterface {
		if (!$this->configured()) {
			return null;
		}
		$config = [
			'version' => 'latest',
			'region' => $this->value(self::KEY_REGION) !== '' ? $this->value(self::KEY_REGION) : 'us-east-1',
			'credentials' => ['key' => $this->value(self::KEY_ACCESS_KEY), 'secret' => $this->value(self::KEY_SECRET)],
			'use_path_style_endpoint' => $this->appConfig->getValueBool(Application::APP_ID, self::KEY_PATH_STYLE, true),
		];
		if ($this->value(self::KEY_ENDPOINT) !== '') {
			$config['endpoint'] = $this->value(self::KEY_ENDPOINT);
		}
		return new S3Client($config);
	}

	private function value(string $key): string {
		return trim($this->appConfig->getValueString(Application::APP_ID, $key, ''));
	}
}
