<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ArchiefMeta\Retention;

use RuntimeException;

/** The storage could not be asked whether an object is locked. */
class StorageLockUnreadable extends RuntimeException {
}
