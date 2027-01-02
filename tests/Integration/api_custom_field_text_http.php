<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Refuse invalid field text before the first write, including a create reservation. */
function checkCustomFieldText(string $base, string $writer): void
{
    $route = '/api/index.php/v1/item/';
    $create = [
        'folder_id' => 10, 'label' => 'Field text check', 'password' => bin2hex(random_bytes(12)),
        'login' => '', 'email' => '', 'url' => '', 'tags' => '', 'anyone_can_modify' => 0,
    ];
    DB::insert(prefixTable('items'), ['id' => 917, 'id_tree' => 10, 'label' => 'Before field update']);
    $update = ['id' => 917, 'label' => 'Must not change'];
    $state = static fn (): array => [
        DB::queryFirstRow('SELECT label, revision FROM %b WHERE id = 917', prefixTable('items')),
        DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('items')),
        DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('categories_items')),
        DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('api_idempotency')),
        DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 917', prefixTable('log_items')),
    ];
    $before = $state();
    $fields = [['id' => 1, 'value' => 'Café 🔐'], ['id' => 2, 'value' => "private-marker\xC3\x28"]];
    foreach ([$fields, '[{"id":2,"value":"\uD800"}]'] as $input) {
        $params = ['fields' => $input];
        $form = ['content_type' => 'application/x-www-form-urlencoded', 'body' => http_build_query($create + $params)];
        foreach ([
            attachmentRequest($base, 'POST', $route . 'create', $writer, bin2hex(random_bytes(16)), $form),
            attachmentRequest($base, 'PUT', $route . 'update?' . http_build_query($update + $params), $writer),
        ] as $request) {
            [, $body] = attachmentExpect(422, $request, 'Invalid custom field');
            $problem = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            attachmentCheck(str_contains($problem['detail'], 'UTF-8') && !str_contains($body, 'private-marker'),
                'Invalid field response lost the reason or disclosed the value');
        }
    }
    foreach (['POST' => 'create', 'PUT' => 'update'] as $method => $action) {
        $malformed = ['content_type' => 'application/json', 'body' => '{"fields":'];
        attachmentExpect(400, attachmentRequest($base, $method, $route . $action, $writer, null, $malformed),
            'Malformed item body');
    }
    attachmentCheck($state() === $before, 'Rejected field changed the item, history or idempotency state');
    DB::delete(prefixTable('items'), 'id = 917');
    echo "Custom field text validation passed.\n";
}
