<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/** Exercise create and partial update through the item routes with the disposable HTTP fixture. */
function checkItemAddresses(string $base, string $writer): void
{
    $item = '/api/index.php/v1/item/';
    $json = static fn (array $body): array => [
        'content_type' => 'application/json',
        'body' => json_encode($body, JSON_THROW_ON_ERROR),
    ];
    $create = [
        'folder_id' => 10, 'label' => 'Address check', 'password' => bin2hex(random_bytes(12)),
        'login' => '', 'email' => '', 'url' => '', 'tags' => '', 'anyone_can_modify' => 0,
    ];
    $legacy = ['email' => 'ancien@école.test', 'url' => 'https://example.test/équipe'];
    $description = '<p>R&amp;D<br>Été</p>';
    DB::insert(prefixTable('items'), $legacy + [
        'id' => 916, 'id_tree' => 10, 'label' => 'Before', 'description' => $description,
    ]);
    DB::insert(prefixTable('cache'), ['id' => 916]);
    $read = static fn (): array => DB::queryFirstRow(
        'SELECT label, email, url, description, revision FROM %b WHERE id = 916', prefixTable('items')
    );
    $before = $read();
    attachmentExpect(409, attachmentRequest($base, 'PUT', $item . 'update', $writer, null,
        $json(['id' => 916, 'revision' => 1, 'email' => 'élève@example.test'])), 'Check revision before validation');
    foreach ([
        ['email', 'élève+test@example.test'],
        ['email', 'eleve@école.test'],
        ['url', 'https://école.test/'],
        ['url', 'https://example.test/été?q=a+b&x=%2B'],
    ] as [$field, $value]) {
        $invalid = [$field => $value];
        foreach ([
            ['PUT', 'update', $invalid + ['id' => 916, 'label' => 'After', 'revision' => 0]],
            ['POST', 'create', $invalid + $create],
        ] as [$method, $action, $body]) {
            [, $response] = attachmentExpect(422, attachmentRequest($base, $method, $item . $action, $writer, null,
                $json($body)), 'Reject an unsupported address on ' . $action);
            $detail = json_decode($response, true, 512, JSON_THROW_ON_ERROR)['detail'];
            attachmentCheck(stripos($detail, $field) !== false && !str_contains($detail, $value),
                'The error must identify the field without repeating its value');
        }
    }
    attachmentCheck($read() === $before
        && !DB::queryFirstField('SELECT 1 FROM %b WHERE label = %s', prefixTable('items'), $create['label'])
        && !DB::queryFirstField('SELECT 1 FROM %b WHERE id_item = 916', prefixTable('log_items')),
        'A refused save changed an item or its history');

    foreach ([['label' => 'Partial'], ['label' => 'Resent'] + $legacy] as $changes) {
        attachmentExpect(200, attachmentRequest($base, 'PUT', $item . 'update', $writer, null,
            $json(['id' => 916] + $changes)), 'Edit a label without rewriting legacy fields');
        $saved = $read();
        attachmentCheck($saved['label'] === $changes['label'] && $saved['email'] === $legacy['email']
            && $saved['url'] === $legacy['url'] && $saved['description'] === $description,
            'An edit changed an existing address or the rich description');
    }

    $ascii = ['email' => 'eleve+test@example.test', 'url' => 'https://xn--cole-9oa.test/%C3%A9t%C3%A9?q=a+b&x=%2B'];
    // Resend an existing URL to avoid any favicon lookup.
    DB::update(prefixTable('items'), ['url' => $ascii['url']], 'id = 916');
    attachmentExpect(200, attachmentRequest($base, 'PUT', $item . 'update', $writer, null,
        $json(['id' => 916] + $ascii)), 'Save supported ASCII addresses');
    $saved = $read();
    attachmentCheck($saved['email'] === $ascii['email'] && $saved['url'] === $ascii['url'], 'ASCII addresses changed');
    echo "Item address validation and partial updates passed.\n";
}
