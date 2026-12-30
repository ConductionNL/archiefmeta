<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

spl_autoload_register(static function (string $class): void {
	if (str_starts_with($class, 'RecordResolver\\')) {
		$file = __DIR__ . '/' . substr($class, strlen('RecordResolver\\')) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
});
