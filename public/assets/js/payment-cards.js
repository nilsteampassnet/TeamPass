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
    const cardDigits = number => number.replace(/[\s-]/g, '');
    const isBankId = bank => typeof bank === 'string' && /^[a-z0-9][a-z0-9-]{0,62}$/.test(bank);
    const cardNetworks = {
        visa: { id: 'visa', name: 'Visa', icon: 'fa-cc-visa' },
        mastercard: { id: 'mastercard', name: 'Mastercard', icon: 'fa-cc-mastercard' },
        amex: { id: 'amex', name: 'American Express', icon: 'fa-cc-amex' }
    };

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

    function cardValues({ holder, number, expires, bank }) {
        const card = { holder: holder.trim(), number: cardDigits(number), expires: expires.trim() };
        if (!card.holder || [...card.holder].length > 100 || !/^[0-9]{8,19}$/.test(card.number)
            || !/^(0[1-9]|1[0-2])\/[0-9]{4}$/.test(card.expires)) {
            throw new Error('invalid');
        }
        if (bank !== undefined && bank !== '') {
            if (!isBankId(bank)) throw new Error('invalid');
            card.bank = bank;
        }
        return card;
    }

    function cardNumberHasLuhnWarning(number) {
        const digits = cardDigits(number);
        if (!/^[0-9]{8,19}$/.test(digits)) return false;

        let sum = 0;
        for (let index = 0; index < digits.length; index++) {
            const digit = Number(digits[digits.length - index - 1]);
            const product = digit * (1 + index % 2);
            sum += product > 9 ? product - 9 : product;
        }
        return sum % 10 !== 0;
    }

    // Use public card input patterns as a local visual hint, independent of validation and storage.
    function cardNetwork(number) {
        const digits = cardDigits(number);
        if (!/^[0-9]+$/.test(digits)) return null;

        if ([13, 16, 19].includes(digits.length) && digits.startsWith('4')) {
            return cardNetworks.visa;
        }
        const prefix = Number(digits.slice(0, 4));
        if (digits.length === 16 && (/^5[1-5]/.test(digits) || (prefix >= 2221 && prefix <= 2720))) {
            return cardNetworks.mastercard;
        }
        if (digits.length === 15 && /^3[47]/.test(digits)) {
            return cardNetworks.amex;
        }
        return null;
    }

    function cardLogos(card) {
        return { network: cardNetwork(card.number)?.id || '', bank: card.bank || '' };
    }

    function logoAssociatedData(userId, cardId, revision) {
        return encoder.encode(JSON.stringify(['TeamPass payment card logos', 1, userId, cardId, revision]));
    }

    async function encryptLogoPreview(crypto, vault, userId, cardId, revision, logos) {
        const iv = crypto.getRandomValues(new Uint8Array(12));
        // Network and bank IDs are ASCII. Use a fixed length to hide their lengths.
        const payload = encoder.encode(JSON.stringify(logos).padEnd(128));
        const ciphertext = new Uint8Array(await crypto.subtle.encrypt({
            name: 'AES-GCM', iv, additionalData: logoAssociatedData(userId, cardId, revision)
        }, vault.key, payload));
        const preview = new Uint8Array(iv.length + ciphertext.length);
        preview.set(iv);
        preview.set(ciphertext, iv.length);
        return base64(preview);
    }

    async function decryptLogoPreview(crypto, vault, userId, record) {
        const preview = fromBase64(record.logo_preview);
        const clear = new Uint8Array(await crypto.subtle.decrypt({
            name: 'AES-GCM', iv: preview.subarray(0, 12),
            additionalData: logoAssociatedData(userId, record.card_id, record.revision)
        }, vault.key, preview.subarray(12)));
        try {
            const logos = JSON.parse(decoder.decode(clear));
            return {
                network: Object.hasOwn(cardNetworks, logos.network) ? logos.network : '',
                bank: isBankId(logos.bank) ? logos.bank : ''
            };
        } finally {
            clear.fill(0);
        }
    }

    async function encryptCard(crypto, vault, userId, cardId, revision, label, values) {
        const card = cardValues(values);
        const lastFour = card.number.slice(-4);
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const ciphertext = await crypto.subtle.encrypt({
            name: 'AES-GCM', iv, additionalData: associatedData(userId, cardId, revision, label, lastFour)
        }, vault.key, encoder.encode(JSON.stringify(card)));
        const envelope = { version: 1, label, last_four: lastFour, key_tag: vault.tag, iv: base64(iv), ciphertext: base64(ciphertext) };
        const logos = cardLogos(card);
        if (logos.bank || logos.network) {
            envelope.logo_preview = await encryptLogoPreview(crypto, vault, userId, cardId, revision, logos);
        }
        return envelope;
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
        const canCopyNumber = typeof window.ClipboardItem === 'function' && typeof window.navigator.clipboard?.write === 'function';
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
        const unlockButton = find('vault');
        const unlockIcon = find('vault-icon');
        const unlockLabel = find('vault-label');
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
        const networkBadge = find('network');
        const networkIcon = find('network-icon');
        const networkName = find('network-name');
        const numberWarning = find('number-warning');
        const bankRow = find('bank-row');
        const bankSelect = find('bank');
        const bankControl = $(bankSelect);
        const bankLogo = find('bank-logo');
        const bankIcon = find('bank-icon');
        const bankStatus = find('bank-status');
        const saveButton = find('save');
        const saveLabel = saveButton.textContent;
        const status = find('status');
        let current;
        let generation = 0;
        let busy = false;
        let vaultTag;
        let canWrite;
        let hasPasskey;
        let unlockedVault = null;
        let vaultTimer;
        let pendingSave = null;
        let clipboardCleaner = null;
        let banks;
        let loadingBanks = false;
        let cards = [];
        const revealedLogos = new Map();
        const titles = { list: strings.title, new: strings.new, unlock: strings.unlock, edit: strings.details, delete: strings.delete_title };
        const cardIconClass = 'fa-regular fa-credit-card';

        function setStatus(key, failed = false) {
            status.hidden = !key;
            status.className = failed ? 'alert alert-danger' : 'text-muted mb-2';
            status.textContent = key ? (strings[key] || strings.server) : '';
        }

        function editorState() {
            return JSON.stringify([...Object.values(fields).map(field => field.value), bankSelect.value]);
        }

        // Apply the instance-wide clipboard lifetime, even when the vault locks in the meantime.
        function scheduleClipboardClearing() {
            const seconds = parseInt(store.get('teampassSettings')?.clipboard_life_duration) || 0;
            clipboardCleaner?.cleanup();
            clipboardCleaner = null;
            if (seconds <= 0) return false;
            clipboardCleaner = new ClipboardCleaner(seconds);
            clipboardCleaner.scheduleClearing(
                () => toastr.success(TRANSLATIONS_CLIPBOARD.clipboard_cleared, '', { timeOut: 2000, positionClass: 'toast-bottom-right' }),
                () => {}
            );
            return true;
        }

        function updateNetwork() {
            const network = cardNetwork(fields.number.value);
            networkBadge.hidden = network === null;
            networkBadge.title = network?.name ?? '';
            networkIcon.className = network ? 'fa-brands ' + network.icon + ' fa-lg mr-1' : '';
            networkName.textContent = networkBadge.title;
        }

        function updateNumberWarning() {
            numberWarning.hidden = fields.number.disabled || fields.number.readOnly || !cardNumberHasLuhnWarning(fields.number.value);
        }

        function updateBankLogo() {
            const logo = banks?.get(bankSelect.value)?.logo?.png;
            bankLogo.hidden = !logo;
            bankIcon.hidden = !bankSelect.value || !!logo;
            if (logo) {
                bankLogo.src = 'data:image/png;base64,' + logo;
            } else {
                bankLogo.removeAttribute('src');
            }
        }

        function selectBank(id) {
            bankSelect.querySelector('[data-bank-unknown]')?.remove();
            if (id && !banks?.has(id)) {
                const unknown = new Option(strings.bank_unknown, id);
                unknown.dataset.bankUnknown = '';
                bankSelect.add(unknown);
            }
            bankSelect.value = id;
            bankSelect.disabled = !banks || (current?.mode !== 'new' && !(current?.mode === 'edit' && canWrite));
            bankControl.trigger('change');
        }

        async function loadBanks() {
            if (banks || loadingBanks) return;
            loadingBanks = true;
            try {
                const response = await fetch(modal.dataset.bankCatalog, { credentials: 'same-origin', redirect: 'error' });
                if (!response.ok) throw new Error();
                const catalogue = await response.json();
                if (catalogue.version !== 1 || !Array.isArray(catalogue.banks)) throw new Error();

                const locale = document.documentElement.lang || undefined;
                let countryNames;
                try {
                    countryNames = new Intl.DisplayNames(locale, { type: 'region' });
                } catch {
                    // Country codes remain usable in browsers without localized display names.
                }
                const labels = catalogue.banks.map(bank => ({
                    ...bank, label: bank.name + ' · ' + (countryNames?.of(bank.country) || bank.country)
                }));
                labels.sort((first, second) => first.label.localeCompare(second.label));

                const selected = bankSelect.value;
                banks = new Map(labels.map(bank => [bank.id, bank]));
                bankSelect.replaceChildren(bankSelect.options[0]);
                for (const bank of labels) bankSelect.add(new Option(bank.label, bank.id));
                bankStatus.hidden = true;
                selectBank(selected);
                renderCards();
            } catch {
                bankStatus.textContent = strings.bank_unavailable;
                bankStatus.hidden = false;
            } finally {
                loadingBanks = false;
            }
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
            addButton.hidden = !listing || !canWrite || !hasPasskey || (vaultTag !== null && unlockedVault === null);
            saveButton.hidden = form.hidden || (view === 'edit' && !canWrite);
            saveButton.disabled = saveButton.hidden;
            deleteConfirm.hidden = !deleting;
            backButton.hidden = listing;
            closeButton.hidden = !listing;
        }

        function clearEditor() {
            form.reset();
            $(fields.number).inputmask('setvalue', '');
            $(fields.expires).inputmask('setvalue', '');
            updateNetwork();
            updateNumberWarning();
            current = null;
            if (bankControl.hasClass('select2-hidden-accessible')) bankControl.select2('close');
            selectBank('');
            deleteLabel.textContent = '';
            showPanel('list');
        }

        function discardVault() {
            clearTimeout(vaultTimer);
            const token = unlockedVault?.token;
            unlockedVault = null;
            revealedLogos.clear();
            if (token) request({ type: 'lock', read_token: token }).catch(() => {});
        }

        function resetSensitiveView() {
            generation++;
            busy = false;
            pendingSave = null;
            discardVault();
            clearEditor();
            renderCards();
            setStatus('');
        }

        function expireVault() {
            if (pendingSave) {
                // The card is already encrypted and the save has its own passkey challenge.
                pendingSave.expired = true;
                discardVault();
                clearEditor();
                renderCards();
                setStatus('expired_saving');
            } else {
                // Revealing a card opens the same form, so only report a loss when something was typed.
                const edited = ['new', 'edit'].includes(current?.mode) && editorState() !== current.initial;
                resetSensitiveView();
                setStatus(edited ? 'expired_edit' : 'locked', edited);
            }
            unlockButton.focus();
        }

        async function request(data) {
            const response = await fetch('./sources/payment_cards.queries.php', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                keepalive: data.type === 'lock',
                body: new URLSearchParams({ key: modal.dataset.key, data: JSON.stringify(data) })
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.reason || 'server');
            return result;
        }

        async function authenticate(operation, active, envelope) {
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
                        cards = [];
                        discardVault();
                        clearEditor();
                        renderCards();
                        addButton.hidden = true;
                        $('#jstree').jstree(true)?.delete_node(nodeId);
                    } else if (error.message === 'locked') {
                        resetSensitiveView();
                    } else if (error.message === 'passkeys_disabled') {
                        hasPasskey = false;
                        resetSensitiveView();
                    }
                    setStatus(error.message, true);
                }
            } finally {
                if (active()) busy = false;
            }
        }

        function showEditor(mode, card, values = null) {
            clearEditor();
            const newVault = mode === 'new' && vaultTag === null;
            const unlocking = mode === 'unlock';
            current = { mode, card, newVault, newId: mode === 'new' ? hex(crypto.getRandomValues(new Uint8Array(16))) : null };
            showPanel(mode);
            find('setup').hidden = !newVault;
            keySaved.disabled = !newVault;
            find('key-row').hidden = !unlocking;
            keyField.required = unlocking;
            saveButton.textContent = unlocking ? titles[mode] : saveLabel;
            Object.entries(fields).forEach(([name, field]) => {
                field.disabled = unlocking;
                field.closest('.form-group').hidden = unlocking;
                field.readOnly = mode === 'edit' && !canWrite;
                field.value = values?.[name] || '';
            });
            updateNetwork();
            updateNumberWarning();
            bankRow.hidden = unlocking;
            selectBank(values?.bank || '');
            current.initial = editorState();
            if (newVault) issuedCode.value = recoveryCode(crypto.getRandomValues(new Uint8Array(32)));
            (unlocking ? keyField : fields.label).focus();
        }

        function makeIcon(className, label = '') {
            const icon = document.createElement('i');
            icon.className = className;
            if (label) {
                icon.title = label;
                icon.setAttribute('role', 'img');
                icon.setAttribute('aria-label', label);
            } else {
                icon.setAttribute('aria-hidden', 'true');
            }
            return icon;
        }

        function makeButton(text, icon, handler, label = text, title = label) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-default d-inline-flex align-items-center text-nowrap';
            button.append(makeIcon(icon + ' fa-fw mr-1 d-none d-sm-inline-block'), text);
            if (title !== text) {
                button.title = title;
            }
            if (label !== text) {
                button.setAttribute('aria-label', label);
            }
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

        function rememberLogos(cardId, revision, logos) {
            if (logos.bank || logos.network) {
                revealedLogos.set(cardId, { revision, ...logos });
            } else {
                revealedLogos.delete(cardId);
            }
        }

        function renderCards() {
            list.replaceChildren();
            unlockButton.hidden = !hasPasskey || cards.length === 0;
            unlockLabel.textContent = unlockedVault ? strings.lock : strings.unlock;
            unlockIcon.classList.toggle('fa-lock', unlockedVault !== null);
            unlockIcon.classList.toggle('fa-lock-open', unlockedVault === null);
            cards.forEach(card => {
                const row = document.createElement('li');
                row.className = 'list-group-item d-flex flex-wrap align-items-center py-2';
                row.style.gap = '.5rem 1rem';
                const caption = document.createElement('span');
                caption.className = 'd-flex align-items-center text-break mw-100 my-1';
                const marks = document.createElement('span');
                marks.className = 'flex-shrink-0 text-muted mr-2';
                marks.style.display = 'inline-grid';
                marks.style.gridTemplateColumns = '2.25rem 1.5rem';
                marks.style.placeItems = 'center';
                const label = document.createElement('span');
                const masked = document.createElement('span');
                masked.className = 'text-muted text-nowrap ml-2';
                masked.textContent = '•••• ' + card.last_four;
                const logos = revealedLogos.get(card.card_id);
                const currentLogos = logos?.revision === card.revision ? logos : null;
                const network = currentLogos?.network && cardNetworks[currentLogos.network];
                const bank = currentLogos?.bank && banks?.get(currentLogos.bank);
                if (currentLogos?.bank) {
                    const fallback = makeIcon('fa-solid fa-building-columns', bank?.name ?? strings.bank_unknown);
                    if (bank?.logo) {
                        const image = document.createElement('img');
                        image.alt = bank.name;
                        image.title = bank.name;
                        image.className = 'bg-white rounded p-1 mw-100';
                        image.style.maxHeight = '1.5rem';
                        image.addEventListener('error', () => image.replaceWith(fallback), { once: true });
                        image.src = 'data:image/png;base64,' + bank.logo.png;
                        marks.append(image);
                    } else {
                        marks.append(fallback);
                    }
                }
                if (network) {
                    const icon = makeIcon('fa-brands ' + network.icon, network.name);
                    icon.style.gridColumn = '2';
                    marks.append(icon);
                }
                if (!currentLogos?.bank && !network) {
                    marks.append(makeIcon(cardIconClass + ' fa-fw'));
                }
                label.append(card.label, masked);
                caption.append(marks, label);
                const actions = document.createElement('span');
                actions.className = 'd-flex flex-wrap justify-content-end mw-100 ml-auto';
                actions.style.gap = '.375rem';
                if (hasPasskey && unlockedVault) {
                    actions.append(makeButton(strings.open, 'fa-regular fa-eye', () => {
                        run(active => viewCard(card, active));
                    }, `${strings.open} ${card.label}`, strings.view));
                    if (canCopyNumber) {
                        actions.append(makeButton(strings.copy, 'fa-regular fa-copy', () => {
                            run(active => copyCardNumber(card, active));
                        }, strings.copy_number));
                    }
                }
                if (hasPasskey && canWrite) {
                    actions.append(makeButton(strings.delete, 'fa-solid fa-trash', () => {
                        if (!busy) showDelete(card);
                    }));
                }
                row.append(caption);
                if (actions.childElementCount > 0) row.append(actions);
                list.append(row);
            });
        }

        async function loadCards(active) {
            const result = await request({ type: 'list' });
            if (!active()) return;
            clearEditor();
            cards = result.cards;
            const revisions = new Map(cards.map(card => [card.card_id, card.revision]));
            for (const [id, logos] of revealedLogos) {
                if (revisions.get(id) !== logos.revision) revealedLogos.delete(id);
            }
            vaultTag = result.key_tag;
            canWrite = result.can_write;
            const supported = !!crypto?.subtle && window.tpWebauthnLogin?.supported() === true;
            hasPasskey = result.has_passkey && supported;
            if (unlockedVault && (!hasPasskey || unlockedVault.tag !== vaultTag)) discardVault();
            showPanel('list');
            renderCards();
            if (!result.passkeys_enabled) {
                setStatus('passkeys_disabled');
            } else if (!result.has_passkey) {
                setStatus('passkey_required');
            } else {
                setStatus(!supported ? 'browser' : (cards.length === 0 ? 'empty' : ''));
            }
        }

        async function unlockVault(vault, active) {
            const reply = await authenticate({ action: 'unlock' }, active);
            if (!active()) {
                if (reply) request({ type: 'lock', read_token: reply.read_token }).catch(() => {});
                return;
            }
            unlockedVault = { ...vault, token: reply.read_token };
            vaultTimer = setTimeout(expireVault, reply.read_seconds * 1000);
            keyField.value = '';
            const previews = await Promise.all(reply.logos.map(async record => {
                try {
                    return { record, logos: await decryptLogoPreview(crypto, vault, userId, record) };
                } catch {
                    return null;
                }
            }));
            if (!active()) return;
            for (const preview of previews) {
                if (!preview) continue;
                const { record, logos } = preview;
                rememberLogos(record.card_id, record.revision, logos);
            }
            // A card may have been updated in another tab since this list was opened.
            await loadCards(active);
        }

        async function readCard(card, active) {
            const vault = unlockedVault;
            if (vault === null) throw new Error('locked');
            const reply = await request({ type: 'read', card_id: card.card_id, revision: card.revision, read_token: vault.token });
            if (!active()) throw new Error('locked');
            const values = await decryptCard(crypto, vault, userId, card.card_id, card.revision, reply.envelope)
                .catch(() => { throw new Error('wrong_key'); });
            if (!active()) throw new Error('locked');
            return { ...values, label: reply.envelope.label };
        }

        async function viewCard(card, active) {
            const values = await readCard(card, active);
            if (active()) {
                rememberLogos(card.card_id, card.revision, cardLogos(values));
                renderCards();
                showEditor('edit', card, values);
            }
        }

        async function copyCardNumber(card, active) {
            const number = readCard(card, active).then(values => {
                if (!active()) throw new Error('locked');
                return new Blob([values.number], { type: 'text/plain' });
            });
            let clearing = false;
            // Start the clipboard write in the click handler while the read and decryption are pending.
            const write = (async () => {
                try {
                    await window.navigator.clipboard.write([new window.ClipboardItem({ 'text/plain': number })]);
                } catch {
                    throw new Error('copy_failed');
                }
                clearing = scheduleClipboardClearing();
            })();
            await Promise.all([number, write]);
            if (active()) setStatus(clearing ? 'number_copied_clearing' : 'number_copied');
        }

        if ($.fn.select2) {
            bankControl.select2({ theme: 'bootstrap4', width: '100%', dropdownParent: $(modal) });
            const selection = bankControl.next().find('.select2-selection--single');
            selection.addClass('d-flex align-items-center');
            selection.find('.select2-selection__rendered').addClass('my-0').css('line-height', '1.5');
            bankControl.on('select2:open', () => {
                window.setTimeout(() => {
                    modal.querySelector('.select2-container--open .select2-search__field')?.focus();
                }, 0);
            });
        }
        bankControl.on('change', updateBankLogo);
        bankLogo.addEventListener('error', () => {
            bankLogo.hidden = true;
            bankIcon.hidden = !bankSelect.value;
        });
        $(fields.number).on('blur', updateNumberWarning).on('input', () => {
            updateNetwork();
            if (!numberWarning.hidden) updateNumberWarning();
        });
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (!current || saveButton.disabled) return;
            run(async active => {
                const { mode, card, newVault, newId } = current;
                if (newVault && !keySaved.checked) {
                    throw new Error('key_not_saved');
                }
                const vault = mode === 'unlock' || newVault
                    ? await readKey(crypto, newVault ? issuedCode.value : keyField.value)
                    : unlockedVault;
                if (vault === null) throw new Error('locked');
                if (vaultTag !== null && vault.tag !== vaultTag) throw new Error('wrong_key');
                if (!active()) return;
                if (mode === 'unlock') {
                    await unlockVault(vault, active);
                    return;
                }
                updateNumberWarning();
                const label = fields.label.value.trim();
                if (!label || /[\x00-\x1f\x7f]/.test(label) || /(?:\d[ -]?){8}/.test(label)) throw new Error('invalid');
                const cardId = card?.card_id || newId;
                const revision = card?.revision || 0;
                const values = {
                    holder: fields.holder.value, number: fields.number.value, expires: fields.expires.value, bank: bankSelect.value
                };
                const logos = cardLogos(values);
                const envelope = await encryptCard(crypto, vault, userId, cardId, revision + 1, label, values);
                if (!active()) return;
                const save = { expired: false };
                pendingSave = save;
                try {
                    await authenticate({ action: mode === 'new' ? 'create' : 'update', card_id: cardId, revision }, active, envelope);
                    if (!active()) return;
                    if (unlockedVault) rememberLogos(cardId, revision + 1, logos);
                    await loadCards(active);
                    if (active() && save.expired) setStatus('saved_locked');
                } catch (error) {
                    // The form was cleared when the vault expired: say that the card must be entered again.
                    throw save.expired && error.message === 'passkey_failed' ? new Error('expired_unsaved') : error;
                } finally {
                    if (pendingSave === save) pendingSave = null;
                }
            });
        });

        deleteConfirm.addEventListener('click', () => {
            if (current?.mode !== 'delete') return;
            const { card } = current;
            run(async active => {
                await authenticate({ action: 'delete', card_id: card.card_id, revision: card.revision }, active);
                if (active()) await loadCards(active);
            });
        });
        unlockButton.addEventListener('click', () => {
            if (busy || !hasPasskey || cards.length === 0) return;
            if (unlockedVault) {
                resetSensitiveView();
            } else {
                showEditor('unlock', null);
            }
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
            cards = [];
            list.replaceChildren();
            unlockButton.hidden = true;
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
                loadBanks();
                run(loadCards);
            }
        };
    }

    if (typeof module !== 'undefined') {
        module.exports = { readKey, recoveryCode, encryptCard, decryptCard, cardNetwork, decryptLogoPreview, cardNumberHasLuhnWarning };
    } else {
        window.tpPaymentCards = { attach };
    }
})();
