<?php
declare(strict_types=1);

/**
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Folder limits shared by the API router and the WebSocket daemon. */
final class ApiFolderScope
{
    /**
     * The issuer serializes an unset database limit as the empty string.
     * Only that explicit string leaves grants unchanged. Reject the entire
     * list on malformed input, including overflowing or partially numeric IDs.
     *
     * @return int[]|null null for no additional limit, [] for no folders
     */
    private static function parse(mixed $value): ?array
    {
        if ($value === '') {
            return null;
        }
        if (!is_string($value)) {
            return [];
        }

        $ids = [];
        foreach (explode(',', $value) as $part) {
            $id = (int) $part;
            if ($id <= 0 || (string) $id !== $part) {
                return [];
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    /**
     * Retain both the signed ceiling and subsequent account restrictions.
     * Older JWTs can also carry a non-empty snapshot in folders_list.
     *
     * @return int[]|null
     */
    public static function limit(array $claims, mixed $current): ?array
    {
        $limit = self::parse($claims['allowed_folders'] ?? null);
        foreach ([$current, $claims['folders_list'] ?? ''] as $value) {
            $ids = self::parse($value);
            if ($ids !== null) {
                $limit = $limit === null ? $ids : array_values(array_intersect($limit, $ids));
            }
        }
        return $limit;
    }

    /** Resolve fresh role, direct, denial and personal grants before applying API limits. */
    public static function liveFolders(int $userId, array $settings, ?array $limit): array
    {
        if ($userId <= 0 || $limit === []) {
            return [];
        }
        $folders = securityPostureAuthorizedFolderIds($userId, $settings);
        return $limit === null ? $folders : array_values(array_intersect($folders, $limit));
    }
}
