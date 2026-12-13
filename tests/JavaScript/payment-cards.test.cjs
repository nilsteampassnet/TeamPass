/**
 * This file is part of TeamPass, a collaborative passwords manager.
 * Copyright 2009-2026 TeamPass.net
 * SPDX-License-Identifier: GPL-3.0-only
 */

const assert = require('node:assert/strict');
const { webcrypto } = require('node:crypto');
const test = require('node:test');
const { readKey, recoveryCode, encryptCard, decryptCard } = require('../../public/assets/js/payment-cards.js');

const cardId = 'c'.repeat(32);
const label = 'R&D — O\'Brien « carte » <test>';
const fixture = { holder: 'O\'Brien', number: '0000000000001234', expires: '10/2030' };
const newKey = async () => readKey(webcrypto, recoveryCode(webcrypto.getRandomValues(new Uint8Array(32))));

test('a saved recovery code opens the card on another browser session', async () => {
    const code = recoveryCode(webcrypto.getRandomValues(new Uint8Array(32)));
    const writer = await readKey(webcrypto, code);
    const stored = await encryptCard(webcrypto, writer, 12, cardId, 1, label, fixture);
    const reader = await readKey(webcrypto, code);

    assert.equal(stored.last_four, '1234');
    assert.equal(stored.label, label);
    assert.ok(!JSON.stringify(stored).includes(fixture.number));
    assert.ok(!JSON.stringify(stored).includes(fixture.expires));
    assert.ok(!JSON.stringify(stored).includes(code));
    assert.deepEqual(await decryptCard(webcrypto, reader, 12, cardId, 1, stored), fixture);
    await assert.rejects(decryptCard(webcrypto, await newKey(), 12, cardId, 1, stored), /wrong_key/);
    await assert.rejects(readKey(webcrypto, 'an ordinary password'), /wrong_key/);
});

test('changing card, account, revision or public metadata invalidates the envelope', async () => {
    const vault = await newKey();
    const stored = await encryptCard(webcrypto, vault, 12, cardId, 1, label, fixture);
    const second = await encryptCard(webcrypto, vault, 12, cardId, 1, label, fixture);
    assert.notEqual(stored.iv, second.iv);
    await assert.rejects(decryptCard(webcrypto, vault, 13, cardId, 1, stored));
    await assert.rejects(decryptCard(webcrypto, vault, 12, 'd'.repeat(32), 1, stored));
    await assert.rejects(decryptCard(webcrypto, vault, 12, cardId, 2, stored));
    await assert.rejects(decryptCard(webcrypto, vault, 12, cardId, 1, { ...stored, label: 'New label' }));
    await assert.rejects(decryptCard(webcrypto, vault, 12, cardId, 1, { ...stored, last_four: '4321' }));
});

test('only the permitted card details are serialized', async () => {
    const vault = await newKey();
    const stored = await encryptCard(webcrypto, vault, 12, cardId, 1, label, { ...fixture, cvv: '000', pin: '0000' });
    assert.deepEqual(await decryptCard(webcrypto, vault, 12, cardId, 1, stored), fixture);
    await assert.rejects(encryptCard(webcrypto, vault, 12, cardId, 1, label, { ...fixture, expires: '13/2030' }), /invalid/);
    await assert.rejects(encryptCard(webcrypto, vault, 12, cardId, 1, label, { ...fixture, number: '1' }), /invalid/);
});
