<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */

/** Return the expiry of a creation that is still within its first 24 hours. */
function newBadgeExpiresAt(mixed $createdAt, int $now): ?int
{
    if (!is_int($createdAt) && !is_string($createdAt)) {
        return null;
    }

    $duration = 86400;
    $createdAt = filter_var($createdAt, FILTER_VALIDATE_INT);
    if ($createdAt === false || $createdAt <= 0 || $createdAt > $now || $createdAt <= $now - $duration) {
        return null;
    }

    return $createdAt + $duration;
}
