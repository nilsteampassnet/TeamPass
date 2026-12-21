<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * This file is part of TeamPass, distributed under the GNU General Public
 * License version 3. See https://www.gnu.org/licenses/gpl-3.0.html.
 *
 * @copyright 2009-2026 Teampass.net
 * @license GPL-3.0
 */

/**
 * Release a superseded pair only after commit, including after a lost response.
 * A restored database may contain references shared by multiple accounts.
 */
function cleanupUserAvatars(array $names): void
{
    if (DB::transactionDepth() !== 0) {
        throw new LogicException('Profile image cleanup requires a completed transaction');
    }
    $directory = TEAMPASS_ROOT . '/public/assets/avatars';
    foreach (array_unique($names) as $name) {
        if (!is_string($name) || !preg_match('/\A[a-z0-9][a-z0-9._-]*\.(?:png|jpe?g|gif|webp)\z/i', $name)) {
            continue;
        }
        try {
            if (DB::queryFirstField(
                'SELECT 1 FROM ' . prefixTable('users') . ' WHERE avatar = %s OR avatar_thumb = %s LIMIT 1',
                $name,
                $name
            ) !== null) {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (!is_link($path) && is_file($path) && !@unlink($path)) {
                error_log('TEAMPASS could not remove a retired profile image');
            }
        } catch (Throwable $e) {
            error_log('TEAMPASS could not verify profile image references');
        }
    }
}

/**
 * Publish a newly generated pair, or clear both names for an explicit removal.
 * Serialize changes across sessions of the same account.
 */
function replaceUserAvatar(int $userId, string $avatar = '', string $thumbnail = ''): void
{
    $new = ['avatar' => $avatar, 'avatar_thumb' => $thumbnail];
    try {
        DB::startTransaction();
        $previous = DB::queryFirstRow(
            'SELECT avatar, avatar_thumb FROM ' . prefixTable('users') . '
             WHERE id = %i AND deleted_at IS NULL FOR UPDATE',
            $userId
        );
        if ($previous === null) {
            throw new RuntimeException('Profile is no longer available');
        }
        DB::update(prefixTable('users'), $new, 'id = %i', $userId);
        DB::commit();
    } catch (Throwable $error) {
        if (DB::transactionDepth() > 0) {
            DB::rollback();
            cleanupUserAvatars($new);
        }
        // If COMMIT lost its response, the new pair may already be live.
        throw $error;
    }

    cleanupUserAvatars($previous);
}

/**
 * Delete the account inside its caller's transaction and retain the image names
 * for cleanup after commit. The legacy direct deletion also accepts active users.
 */
function deleteAccountCollectAvatars(int $userId, bool $requireDeleted = true): array
{
    $images = DB::queryFirstRow(
        'SELECT avatar, avatar_thumb FROM ' . prefixTable('users') . ' WHERE id = %i'
        . ($requireDeleted ? ' AND deleted_at > 0' : '') . ' FOR UPDATE',
        $userId
    );
    if ($images === null) {
        throw new RuntimeException('Account is no longer available for deletion');
    }
    DB::delete(prefixTable('users'), 'id = %i', $userId);
    return $images;
}
