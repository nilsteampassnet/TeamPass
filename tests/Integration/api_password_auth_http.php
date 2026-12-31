<?php

declare(strict_types=1);

/**
 * Password login through the shared HTTP integration fixture.
 * This file is part of TeamPass, distributed under the GPL-3.0 license.
 */

use TeampassClasses\PasswordManager\PasswordManager;

/**
 * Check exact password matching against local and directory-backed accounts.
 */
function checkPasswordAuth(string $base): void
{
    $manager = new PasswordManager();
    $plain = bin2hex(random_bytes(12)) . '+&%=é';
    foreach ([
        [46, 'local', ' ' . $plain, $plain],
        [47, 'ldap', $plain . ' ', $plain],
        [48, 'local', $plain, ' ' . $plain . ' '],
    ] as [$id, $type, $password, $wrongPassword]) {
        $login = 'password-test-' . $id;
        $apiKey = bin2hex(random_bytes(16));
        $pair = attachmentKeyPair($id);
        $publicKey = base64_encode($pair['publickey']);
        DB::insert(prefixTable('users'), [
            'id' => $id, 'login' => $login, 'pw' => $manager->hashPassword($password),
            'auth_type' => $type, 'public_key' => $publicKey, 'personal_folder' => 0,
        ]);
        DB::insert(prefixTable('user_private_keys'), [
            'user_id' => $id, 'is_current' => 1,
            'private_key' => encryptPrivateKey($password, base64_encode($pair['privatekey'])),
        ]);
        DB::insert(prefixTable('api'), [
            'user_id' => $id, 'value' => encryptUserObjectKey(base64_encode($apiKey), $publicKey),
        ]);

        foreach (['application/json', 'application/x-www-form-urlencoded'] as $format) {
            $authorize = static function (string|array $secret) use ($base, $login, $apiKey, $format): CurlHandle {
                $fields = ['login' => ' ' . $login . ' ', 'password' => $secret, 'apikey' => ' ' . $apiKey . ' '];
                return attachmentRequest($base, 'POST', '/api/index.php/v1/authorize', null, null, [
                    'content_type' => $format,
                    'body' => $format === 'application/json'
                        ? json_encode($fields, JSON_THROW_ON_ERROR)
                        : http_build_query($fields, '', '&'),
                ]);
            };

            $context = $type . ' ' . $id . ' ' . $format;
            [, $body] = attachmentExpect(200, $authorize($password), $context . ' exact password');
            $jwt = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['token'];
            attachmentExpect(200, attachmentRequest($base, 'POST', '/api/index.php/v1/auth/logout', $jwt),
                $context . ' logout');
            [, $refusal] = attachmentExpect(401, $authorize($wrongPassword), $context . ' changed whitespace');
            $error = json_decode($refusal, true, 512, JSON_THROW_ON_ERROR);
            attachmentCheck(!isset($error['token']) && str_contains($error['error'], 'Invalid credentials'),
                $context . ' expected a generic refusal');
            attachmentExpect(400, $authorize(''), $context . ' empty password');
            attachmentExpect(400, $authorize(['invalid']), $context . ' non-string password');
        }
    }
}
