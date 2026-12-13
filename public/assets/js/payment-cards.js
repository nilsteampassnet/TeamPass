/**
 * This file is part of TeamPass, a collaborative passwords manager.
 * Copyright 2009-2026 TeamPass.net
 * SPDX-License-Identifier: GPL-3.0-only
 */

/* global $, window, document */
(() => {
    'use strict';

    const encoder = new TextEncoder();
    const decoder = new TextDecoder('utf-8', { fatal: true });
    const base64 = bytes => btoa(String.fromCharCode(...new Uint8Array(bytes)));
    const fromBase64 = encoded => Uint8Array.from(atob(encoded), character => character.charCodeAt(0));
    const recoveryCode = bytes => base64(bytes).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    const hex = bytes => Array.from(new Uint8Array(bytes), byte => byte.toString(16).padStart(2, '0')).join('');

    async function readKey(crypto, code) {
        const value = code.trim();
        if (!/^[A-Za-z0-9_-]{43}$/.test(value)) {
            throw new Error('wrong_key');
        }
        const bytes = fromBase64(value.replace(/-/g, '+').replace(/_/g, '/') + '=');
        if (recoveryCode(bytes) !== value) {
            throw new Error('wrong_key');
        }
        try {
            return {
                tag: hex(await crypto.subtle.digest('SHA-256', bytes)),
                key: await crypto.subtle.importKey('raw', bytes, 'AES-GCM', false, ['encrypt', 'decrypt'])
            };
        } finally {
            bytes.fill(0);
        }
    }

    function associatedData(userId, cardId, revision, label, lastFour) {
        return encoder.encode(JSON.stringify(['TeamPass payment card', 1, userId, cardId, revision, label, lastFour]));
    }

    function cardValues({ holder, number, expires }) {
        const card = { holder: holder.trim(), number: number.replace(/[ -]/g, ''), expires: expires.trim() };
        if (!card.holder || [...card.holder].length > 100 || !/^[0-9]{8,19}$/.test(card.number)
            || !/^(0[1-9]|1[0-2])\/[0-9]{4}$/.test(card.expires)) {
            throw new Error('invalid');
        }
        return card;
    }

    async function encryptCard(crypto, vault, userId, cardId, revision, label, values) {
        const card = cardValues(values);
        const lastFour = card.number.slice(-4);
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const ciphertext = await crypto.subtle.encrypt({
            name: 'AES-GCM', iv, additionalData: associatedData(userId, cardId, revision, label, lastFour)
        }, vault.key, encoder.encode(JSON.stringify(card)));
        return { version: 1, label, last_four: lastFour, key_tag: vault.tag, iv: base64(iv), ciphertext: base64(ciphertext) };
    }

    async function decryptCard(crypto, vault, userId, cardId, revision, envelope) {
        if (envelope.version !== 1 || envelope.key_tag !== vault.tag) {
            throw new Error('wrong_key');
        }
        const clear = new Uint8Array(await crypto.subtle.decrypt({
            name: 'AES-GCM',
            iv: fromBase64(envelope.iv),
            additionalData: associatedData(userId, cardId, revision, envelope.label, envelope.last_four)
        }, vault.key, fromBase64(envelope.ciphertext)));
        try {
            const card = cardValues(JSON.parse(decoder.decode(clear)));
            if (card.number.slice(-4) !== envelope.last_four) {
                throw new Error('invalid');
            }
            return card;
        } finally {
            clear.fill(0);
        }
    }

    function attach(modal) {
        if (!modal) return null;

        const crypto = window.crypto;
        const parentId = 'li_' + modal.dataset.root;
        const nodeId = 'tp-payment-cards';
        const userId = Number(modal.dataset.user);
        const strings = JSON.parse(modal.dataset.messages);
        const find = name => modal.querySelector('[data-card-' + name + ']');
        const form = find('form');
        const fields = Object.fromEntries([...form.querySelectorAll('[data-card-field]')].map(field => [field.dataset.cardField, field]));
        const maskOptions = { placeholder: '', showMaskOnHover: false };
        $(fields.number).inputmask('9999 9999[ 9999[ 9999[ 999]]]', maskOptions);
        $(fields.expires).inputmask('99/9999', maskOptions);
        const listPanel = find('list-panel');
        const list = find('list');
        const addButton = find('new');
        const backButton = find('back');
        const closeButton = find('close');
        const deletePanel = find('delete-panel');
        const deleteLabel = find('delete-label');
        const deleteConfirm = find('delete-confirm');
        const header = find('header');
        const headerIcon = find('header-icon');
        const heading = find('title');
        const dismissButton = find('dismiss');
        const keyField = find('key');
        const issuedCode = find('issued');
        const keySaved = find('key-saved');
        const saveButton = find('save');
        const saveLabel = saveButton.textContent;
        const status = find('status');
        let current;
        let generation = 0;
        let busy = false;
        let vaultTag;
        let canWrite;
        let hasPasskey;
        let displayTimer;
        const titles = { list: strings.title, new: strings.new, unlock: strings.view, edit: strings.details, delete: strings.delete_title };
        const cardIconClass = 'fa-regular fa-credit-card';

        function setStatus(key, failed = false) {
            status.hidden = !key;
            status.className = failed ? 'alert alert-danger' : 'text-muted mb-2';
            status.textContent = key ? (strings[key] || strings.server) : '';
        }

        function showPanel(view) {
            const deleting = view === 'delete';
            const listing = view === 'list';
            heading.textContent = titles[view];
            header.classList.toggle('bg-warning', deleting);
            header.classList.toggle('bg-primary', !deleting);
            headerIcon.className = (deleting ? 'fa-solid fa-trash' : cardIconClass) + ' mr-2';
            dismissButton.classList.toggle('text-white', !deleting);
            listPanel.hidden = !listing;
            deletePanel.hidden = !deleting;
            form.hidden = listing || deleting;
            addButton.hidden = !listing || !canWrite || !hasPasskey;
            saveButton.hidden = form.hidden || (view === 'edit' && !canWrite);
            saveButton.disabled = saveButton.hidden;
            deleteConfirm.hidden = !deleting;
            backButton.hidden = listing;
            closeButton.hidden = !listing;
        }

        function clearEditor() {
            clearTimeout(displayTimer);
            form.reset();
            $(fields.number).inputmask('setvalue', '');
            $(fields.expires).inputmask('setvalue', '');
            current = null;
            deleteLabel.textContent = '';
            showPanel('list');
        }

        function resetSensitiveView() {
            generation++;
            busy = false;
            clearEditor();
            setStatus('');
        }

        async function request(data) {
            const response = await fetch('./sources/payment_cards.queries.php', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                body: new URLSearchParams({ key: modal.dataset.key, data: JSON.stringify(data) })
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.reason || 'server');
            return result;
        }

        async function authenticate(action, cardId, revision, active, envelope) {
            const operation = { action, card_id: cardId, revision };
            const challenge = await request({ ...operation, type: 'challenge' });
            if (!active()) return null;
            let assertion;
            try {
                assertion = await window.tpWebauthnLogin.assert(challenge.options, '');
            } catch {
                throw new Error('passkey_failed');
            }
            if (!active()) return null;
            return request({ ...operation, type: 'apply', assertion: assertion.credential, ...(envelope ? { envelope } : {}) });
        }

        async function run(task) {
            if (busy) return;
            const ownGeneration = generation;
            const active = () => ownGeneration === generation;
            busy = true;
            setStatus('loading');
            try {
                await task(active);
                if (active() && status.textContent === strings.loading) setStatus('');
            } catch (error) {
                if (active()) {
                    if (error.message === 'unavailable') {
                        clearEditor();
                        list.replaceChildren();
                        addButton.hidden = true;
                        $('#jstree').jstree(true)?.delete_node(nodeId);
                    }
                    setStatus(error.message, true);
                }
            } finally {
                if (active()) busy = false;
            }
        }

        function showEditor(mode, card, key = null, values = null) {
            clearEditor();
            const newVault = mode === 'new' && vaultTag === null;
            current = { mode, card, key, newVault, newId: mode === 'new' ? hex(crypto.getRandomValues(new Uint8Array(16))) : null };
            showPanel(mode);
            find('setup').hidden = !newVault;
            keySaved.disabled = !newVault;
            find('key-row').hidden = mode === 'edit' || newVault;
            keyField.required = !find('key-row').hidden;
            saveButton.textContent = mode === 'unlock' ? strings.view : saveLabel;
            Object.entries(fields).forEach(([name, field]) => {
                field.disabled = mode === 'unlock';
                field.closest('.form-group').hidden = mode === 'unlock';
                field.readOnly = mode === 'edit' && !canWrite;
                field.value = values?.[name] || '';
            });
            if (newVault) issuedCode.value = recoveryCode(crypto.getRandomValues(new Uint8Array(32)));
            if (mode === 'edit') displayTimer = setTimeout(resetSensitiveView, 60000);
            (mode === 'unlock' ? keyField : fields.label).focus();
        }

        function makeIcon(className) {
            const icon = document.createElement('i');
            icon.className = className;
            icon.setAttribute('aria-hidden', 'true');
            return icon;
        }

        function makeButton(text, icon, variant, handler) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-' + variant;
            button.append(makeIcon(icon + ' mr-1'), text);
            button.addEventListener('click', handler);
            return button;
        }

        function showDelete(card) {
            clearEditor();
            current = { mode: 'delete', card };
            deleteLabel.textContent = card.label + ' •••• ' + card.last_four;
            showPanel('delete');
            backButton.focus();
        }

        async function loadCards(active) {
            const result = await request({ type: 'list' });
            if (!active()) return;
            clearEditor();
            list.replaceChildren();
            vaultTag = result.key_tag;
            canWrite = result.can_write;
            const supported = !!crypto?.subtle && window.tpWebauthnLogin?.supported() === true;
            hasPasskey = result.has_passkey && supported;
            showPanel('list');
            result.cards.forEach(card => {
                const row = document.createElement('li');
                row.className = 'list-group-item d-flex flex-wrap justify-content-between align-items-center py-2';
                const caption = document.createElement('span');
                caption.className = 'text-break mr-2 my-1';
                const masked = document.createElement('span');
                masked.className = 'text-muted text-nowrap ml-2';
                masked.textContent = '•••• ' + card.last_four;
                caption.append(makeIcon(cardIconClass + ' fa-fw text-muted mr-2'), card.label, masked);
                const actions = document.createElement('span');
                actions.className = 'btn-group my-1';
                if (hasPasskey) {
                    actions.append(makeButton(strings.view, 'fa-regular fa-eye', 'default', () => {
                        if (!busy) showEditor('unlock', card);
                    }));
                }
                if (hasPasskey && canWrite) {
                    actions.append(makeButton(strings.delete, 'fa-solid fa-trash', 'default', () => {
                        if (!busy) showDelete(card);
                    }));
                }
                row.append(caption);
                if (actions.childElementCount > 0) row.append(actions);
                list.append(row);
            });
            setStatus(!result.has_passkey ? 'passkey_required' : (!supported ? 'browser' : (result.cards.length === 0 ? 'empty' : '')));
        }

        form.addEventListener('submit', event => {
            event.preventDefault();
            if (!current || saveButton.disabled) return;
            run(async active => {
                const { mode, card, key, newVault, newId } = current;
                if (newVault && !keySaved.checked) {
                    throw new Error('key_not_saved');
                }
                const vault = key || await readKey(crypto, newVault ? issuedCode.value : keyField.value);
                if (vaultTag !== null && vault.tag !== vaultTag) throw new Error('wrong_key');
                if (!active()) return;
                if (mode === 'unlock') {
                    const reply = await authenticate('read', card.card_id, card.revision, active);
                    if (!active()) return;
                    const values = await decryptCard(crypto, vault, userId, card.card_id, card.revision, reply.envelope)
                        .catch(() => { throw new Error('wrong_key'); });
                    if (active()) showEditor('edit', card, vault, { ...values, label: reply.envelope.label });
                    return;
                }
                const label = fields.label.value.trim();
                if (!label || /[\x00-\x1f\x7f]/.test(label) || /(?:\d[ -]?){8}/.test(label)) throw new Error('invalid');
                const cardId = card?.card_id || newId;
                const revision = card?.revision || 0;
                const envelope = await encryptCard(crypto, vault, userId, cardId, revision + 1, label, {
                    holder: fields.holder.value, number: fields.number.value, expires: fields.expires.value
                });
                if (!active()) return;
                await authenticate(mode === 'new' ? 'create' : 'update', cardId, revision, active, envelope);
                if (active()) await loadCards(active);
            });
        });

        deleteConfirm.addEventListener('click', () => {
            if (current?.mode !== 'delete') return;
            const { card } = current;
            run(async active => {
                await authenticate('delete', card.card_id, card.revision, active);
                if (active()) await loadCards(active);
            });
        });
        addButton.addEventListener('click', () => { if (!busy && canWrite && hasPasskey) showEditor('new', null); });
        backButton.addEventListener('click', () => {
            if (!busy) {
                clearEditor();
                setStatus('');
            }
        });
        $(modal).on('hide.bs.modal', () => {
            resetSensitiveView();
            list.replaceChildren();
            addButton.hidden = true;
        });
        window.addEventListener('pagehide', resetSensitiveView);

        return {
            nodeId,
            withNode(parent, nodes) {
                if (!Array.isArray(nodes)) return nodes;
                const root = nodes.find(node => node.id === parentId);
                if (root && typeof root.children === 'boolean') {
                    // Sequential trees need an expandable personal root even without real subfolders.
                    return nodes.map(node => node === root ? { ...root, children: true } : node);
                }
                if (!root && parent !== parentId) return nodes;
                const title = document.createElement('span');
                title.append(makeIcon(cardIconClass + ' mr-2'), strings.title);
                return [...nodes, {
                    id: nodeId, parent: parentId, text: title.innerHTML, children: false
                }];
            },
            open() {
                $(modal).modal('show');
                run(loadCards);
            }
        };
    }

    if (typeof module !== 'undefined') {
        module.exports = { readKey, recoveryCode, encryptCard, decryptCard };
    } else {
        window.tpPaymentCards = { attach };
    }
})();
