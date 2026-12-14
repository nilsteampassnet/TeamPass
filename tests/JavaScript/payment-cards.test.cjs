/**
 * This file is part of TeamPass, a collaborative passwords manager.
 * Copyright 2009-2026 TeamPass.net
 * SPDX-License-Identifier: GPL-3.0-only
 */

const assert = require('node:assert/strict');
const { webcrypto } = require('node:crypto');
const test = require('node:test');
const {
    readKey, recoveryCode, encryptCard, decryptCard, cardNetwork, decryptLogoPreview, cardNumberHasLuhnWarning
} = require('../../public/assets/js/payment-cards.js');
const bankCatalogue = require('../../public/assets/data/payment-card-banks.json');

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

test('network hints use complete supported patterns and accept the display mask', () => {
    assert.equal(cardNetwork('4000 0000 0000 1234').icon, 'fa-cc-visa');
    assert.equal(cardNetwork('4000\u00a00000\u202f0000 1234').icon, 'fa-cc-visa');
    assert.equal(cardNetwork('5100-0000-0000-1234').icon, 'fa-cc-mastercard');
    assert.equal(cardNetwork('2221000000001234').icon, 'fa-cc-mastercard');
    assert.equal(cardNetwork('2720990000001234').icon, 'fa-cc-mastercard');
    assert.equal(cardNetwork('3700 000000 01234').icon, 'fa-cc-amex');
    assert.equal(cardNetwork('2721000000001234'), null);
    assert.equal(cardNetwork('0000000000001234'), null);
    assert.equal(cardNetwork('4000 0000'), null);
    assert.equal(cardNetwork('**** **** **** 1234'), null);
});

test('Luhn warns about checksum errors on formatted numbers and leaves incomplete input alone', () => {
    assert.equal(cardNumberHasLuhnWarning('4111 1111-1111\u202f1111'), false);
    assert.equal(cardNumberHasLuhnWarning('3782 822463 10005'), false);
    assert.equal(cardNumberHasLuhnWarning('4111 1111 1111 1112'), true);
    assert.equal(cardNumberHasLuhnWarning('4111'), false);
    assert.equal(cardNumberHasLuhnWarning('**** **** **** 1112'), false);
});

test('a bank selection is optional and travels only inside the encrypted envelope', async () => {
    const vault = await newKey();
    const withBank = { ...fixture, bank: 'nubank' };
    const stored = await encryptCard(webcrypto, vault, 12, cardId, 1, label, withBank);

    assert.ok(!Object.hasOwn(stored, 'bank'));
    assert.deepEqual(await decryptCard(webcrypto, vault, 12, cardId, 1, stored), withBank);

    const removed = await encryptCard(webcrypto, vault, 12, cardId, 2, label, { ...withBank, bank: '' });
    assert.deepEqual(await decryptCard(webcrypto, vault, 12, cardId, 2, removed), fixture);
    await assert.rejects(encryptCard(webcrypto, vault, 12, cardId, 1, label, { ...fixture, bank: '<unknown>' }), /invalid/);
});

test('a logo preview decrypts to only the network and bank and is bound to the card revision', async () => {
    const vault = await newKey();
    const stored = await encryptCard(webcrypto, vault, 12, cardId, 3, label, {
        ...fixture, number: '4000000000001234', bank: 'caixa-economica-federal'
    });
    const differentLogo = await encryptCard(webcrypto, vault, 12, cardId, 4, label, { ...fixture, bank: 'nubank' });
    const preview = { card_id: cardId, revision: 3, logo_preview: stored.logo_preview };

    assert.deepEqual(await decryptLogoPreview(webcrypto, vault, 12, preview), { network: 'visa', bank: 'caixa-economica-federal' });
    assert.notEqual(stored.logo_preview, stored.ciphertext);
    assert.equal(Buffer.from(stored.logo_preview, 'base64').length, 156);
    assert.equal(differentLogo.logo_preview.length, stored.logo_preview.length);
    await assert.rejects(decryptLogoPreview(webcrypto, vault, 12, { ...preview, revision: 2 }));
    await assert.rejects(decryptLogoPreview(webcrypto, vault, 12, { ...preview, card_id: 'b'.repeat(32) }));
    await assert.rejects(decryptLogoPreview(webcrypto, vault, 13, preview));
    await assert.rejects(decryptLogoPreview(webcrypto, vault, 12, { ...preview, logo_preview: stored.iv + stored.ciphertext }));
});

test('existing unpadded logo previews still open', async () => {
    const vault = await newKey();
    const oldLogos = { network: 'visa', bank: 'nubank' };
    const iv = webcrypto.getRandomValues(new Uint8Array(12));
    const ciphertext = await webcrypto.subtle.encrypt({
        name: 'AES-GCM',
        iv,
        additionalData: Buffer.from(JSON.stringify(['TeamPass payment card logos', 1, 12, cardId, 1]))
    }, vault.key, Buffer.from(JSON.stringify(oldLogos)));
    const preview = { card_id: cardId, revision: 1, logo_preview: Buffer.concat([iv, Buffer.from(ciphertext)]).toString('base64') };
    assert.deepEqual(await decryptLogoPreview(webcrypto, vault, 12, preview), oldLogos);
});

test('the shared bank catalogue has stable identifiers and vetted local artwork', () => {
    const { banks } = bankCatalogue;
    assert.equal(bankCatalogue.version, 1);
    assert.equal(new Set(banks.map(bank => bank.id)).size, banks.length);
    const countries = new Set(banks.map(bank => bank.country));
    for (const country of ['AU', 'BR', 'FR', 'IN', 'JP', 'SA', 'US', 'ZA']) assert.ok(countries.has(country));

    for (const bank of banks) {
        assert.match(bank.id, /^[a-z0-9][a-z0-9-]{0,62}$/);
        assert.match(bank.country, /^[A-Z]{2}$/);
        assert.ok(bank.name.trim());
        if (bank.logo) {
            assert.match(bank.logo.source, /^https:\/\/commons\.wikimedia\.org\/wiki\/File:/);
            assert.ok(bank.logo.license);
            const png = Buffer.from(bank.logo.png, 'base64');
            assert.equal(png.subarray(0, 8).toString('hex'), '89504e470d0a1a0a');
            assert.ok(png.length <= 16384);
        }
    }

    for (const id of ['anz', 'nubank', 'societe-generale', 'state-bank-of-india', 'wells-fargo', 'absa']) {
        assert.ok(banks.find(bank => bank.id === id)?.logo);
    }
});
