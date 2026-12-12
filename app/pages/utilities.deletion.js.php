<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 * 
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 * 
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * 
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * 
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * @file      utilities.deletion.js.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
// Load functions
$mainFunctionsPath = __DIR__ . '/../sources/main.functions.php';
if (file_exists($mainFunctionsPath) === false) {
    // Fallback when file is located in includes/libraries
    $mainFunctionsPath = __DIR__ . '/../../sources/main.functions.php';
}
require_once $mainFunctionsPath;

// init
loadClasses();
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

if ($session->get('key') === null) {
    die('Hacking attempt...');
}

// Do checks
$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars($request->request->get('type', ''), ENT_QUOTES, 'UTF-8'),
        ],
        [
            'type' => 'trim|escape',
        ],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
// Handle the case
echo $checkUserAccess->caseHandler();
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('utilities.deletion') === false) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}
$clientMessages = [];
foreach ([
    'automatic_deletion_engaged',
    'belong_of_deleted_folder',
    'confirm_selection_restore',
    'done',
    'empty_list',
    'error',
    'in_progress',
    'loading_data',
    'purging_in_progress',
    'recycled_bin_confirm_permanent_delete',
    'recycled_bin_delete_permanently',
    'recycled_bin_folder_contains_items',
    'recycled_bin_no_selection_in_section',
    'recycled_bin_partial_result',
    'recycled_bin_show_all',
    'recycled_bin_show_selected',
    'restore',
    'server_answer_error',
] as $messageKey) {
    $clientMessages[$messageKey] = $lang->get($messageKey);
}
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
?>

<script>
$(function () {
    const bin = document.getElementById('recycled-bin');
    const selectAll = bin.querySelector('#recycled-bin-select-all');
    const confirmPanel = bin.querySelector('#recycled-bin-confirm');
    const operationStatus = confirmPanel.querySelector('#recycled-bin-operation-status');
    const buttons = Object.fromEntries([...bin.querySelectorAll('[data-bin-action]')]
        .map(button => [button.dataset.binAction, button]));
    const sections = {
        folders: bin.querySelector('#recycled-folders'),
        items: bin.querySelector('#recycled-items'),
        kbs: bin.querySelector('#recycled-kbs'),
    };
    const messages = <?php echo json_encode($clientMessages, $jsonFlags); ?>;
    const key = <?php echo json_encode($session->get('key'), $jsonFlags); ?>;
    const utilitiesUrl = 'sources/utilities.queries.php';
    const kbUrl = 'sources/kb.queries.php';
    const resultToastOptions = {timeOut: 5000, extendedTimeOut: 1000, progressBar: true};
    let confirmation = null;
    let busy = false;

    function selectionInputs() {
        return [...bin.querySelectorAll('.recycled-bin-select')];
    }

    function syncSelection() {
        const inputs = selectionInputs();
        const selected = inputs.filter(input => input.checked).length;
        selectAll.checked = selected > 0 && selected === inputs.length;
        selectAll.indeterminate = selected > 0 && selected < inputs.length;
        selectAll.disabled = busy || confirmation !== null || inputs.length === 0;
        buttons.restore.disabled = busy || selected === 0;
        buttons.delete.disabled = busy || selected === 0;
        buttons.refresh.disabled = busy || confirmation !== null;
        buttons.submit.disabled = busy || selected === 0;
        for (const input of inputs) {
            input.disabled = busy || confirmation !== null;
        }
    }

    async function postQuery(url, type, data) {
        const payload = {type, key};
        if (data !== undefined) {
            payload.data = prepareExchangedData(JSON.stringify(data), 'encode', key);
        }
        let response;
        try {
            const raw = await $.ajax({url, method: 'POST', data: payload});
            // These endpoints return plain fields. Preserve their text and render it at text-only sinks.
            response = prepareExchangedData(raw, 'decode', key, '', '', false);
        } catch {
            throw new Error(messages.server_answer_error);
        }
        if (response?.error !== false) {
            throw new Error(typeof response?.message === 'string' && response.message
                ? response.message
                : messages.server_answer_error);
        }
        return response;
    }

    function showSectionStatus(section, message, isError = false) {
        const status = section.querySelector('[data-bin-status]');
        status.classList.toggle('text-danger', isError);
        status.classList.toggle('text-muted', !isError);
        status.hidden = message === '';
        status.textContent = message;
    }

    function decodeDisplayText(value) {
        // Keep literal markup as text and decode stored entities only once.
        return htmlDecode('<span>' + String(value ?? '').replaceAll('<', '&lt;') + '</span>');
    }

    function renderSection(name, records) {
        const section = sections[name];
        const rows = section.querySelector('tbody');
        for (const record of records) {
            const id = Number(name === 'kbs' ? record.trash_id : record.id);
            if (!Number.isSafeInteger(id) || id <= 0) {
                continue;
            }

            const labelSource = name === 'folders' ? record.path || record.label : record.label || record.path;
            const label = decodeDisplayText(labelSource);
            const {name: fullName, login} = record;
            const author = name === 'kbs'
                ? record.deleted_by
                : [fullName, login ? `[${login}]` : ''].filter(Boolean).join(' ');
            const row = rows.insertRow();
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.className = 'recycled-bin-select';
            checkbox.value = String(id);
            checkbox.dataset.section = name;
            checkbox.disabled = busy;
            checkbox.setAttribute('aria-label', label || String(id));
            const selectionCell = row.insertCell();
            selectionCell.className = 'pl-3';
            selectionCell.append(checkbox);

            const labelCell = row.insertCell();
            labelCell.className = 'font-weight-bold text-break';
            labelCell.textContent = label;
            const notes = [];
            if (name === 'folders' && Number(record.items_count) > 0) {
                notes.push(messages.recycled_bin_folder_contains_items.replace('%s', Number(record.items_count)));
            }
            if (name === 'items' && record.folder_deleted === true) {
                notes.push(messages.belong_of_deleted_folder);
            }
            if (name === 'items' && record.del_enabled === true && Number(record.del_type) === 1 && Number(record.del_value) === 0) {
                notes.push(messages.automatic_deletion_engaged);
            }
            for (const note of notes) {
                const description = document.createElement('small');
                description.className = 'd-block text-muted font-weight-normal';
                description.textContent = note;
                labelCell.append(description);
            }

            if (name !== 'folders') {
                const context = row.insertCell();
                context.className = 'text-break';
                context.textContent = decodeDisplayText(name === 'items'
                    ? record.folder_path || record.folder_label
                    : record.category);
            }
            const date = row.insertCell();
            date.className = 'text-break text-right pr-2';
            date.textContent = record.date || '';
            const authorCell = row.insertCell();
            authorCell.className = 'text-break';
            authorCell.textContent = decodeDisplayText(author);
        }

        const count = section.querySelector('[data-bin-count]');
        count.textContent = String(rows.rows.length);
        count.hidden = false;
        const empty = rows.rows.length === 0;
        section.querySelector('[data-bin-table]').hidden = empty;
        showSectionStatus(section, empty ? messages.empty_list : '');
    }

    async function loadGroup(url, type, fields) {
        for (const name of Object.keys(fields)) {
            const section = sections[name];
            section.querySelector('tbody').replaceChildren();
            section.querySelector('[data-bin-table]').hidden = true;
            section.querySelector('[data-bin-count]').hidden = true;
            showSectionStatus(section, messages.loading_data);
        }
        try {
            const response = await postQuery(url, type);
            for (const [name, field] of Object.entries(fields)) {
                if (Array.isArray(response[field])) {
                    renderSection(name, response[field]);
                } else {
                    showSectionStatus(sections[name], messages.server_answer_error, true);
                }
            }
        } catch (error) {
            for (const name of Object.keys(fields)) {
                showSectionStatus(sections[name], error.message, true);
            }
        }
    }

    async function reloadLists() {
        busy = true;
        syncSelection();
        try {
            const requests = [loadGroup(utilitiesUrl, 'recycled_bin_elements', {folders: 'folders', items: 'items'})];
            if (sections.kbs) {
                requests.push(loadGroup(kbUrl, 'load_deleted_kbs', {kbs: 'entries'}));
            }
            await Promise.all(requests);
        } finally {
            busy = false;
            syncSelection();
        }
    }

    function displayPreview(selectedOnly) {
        for (const section of Object.values(sections).filter(Boolean)) {
            const inputs = [...section.querySelectorAll('.recycled-bin-select')];
            if (inputs.length === 0) {
                continue;
            }
            for (const input of inputs) {
                input.closest('tr').hidden = selectedOnly && !input.checked;
            }
            const emptyPreview = selectedOnly && !inputs.some(input => input.checked);
            section.querySelector('[data-bin-table]').hidden = emptyPreview;
            showSectionStatus(section, emptyPreview ? messages.recycled_bin_no_selection_in_section : '');
        }
        buttons.preview.textContent = selectedOnly ? messages.recycled_bin_show_all : messages.recycled_bin_show_selected;
    }

    function openConfirmation(action) {
        const selected = selectionInputs().filter(input => input.checked);
        if (busy || selected.length === 0) {
            return;
        }
        const deleting = action === 'delete';
        const title = deleting ? messages.recycled_bin_delete_permanently : messages.restore;
        confirmation = {action, selectedOnly: true};
        confirmPanel.querySelector('#recycled-bin-confirm-title').textContent = title;
        confirmPanel.querySelector('#recycled-bin-confirm-message').textContent = deleting
            ? messages.recycled_bin_confirm_permanent_delete
            : messages.confirm_selection_restore;
        confirmPanel.querySelector('#recycled-bin-selected-count').textContent = String(selected.length);
        buttons.submit.textContent = title;
        buttons.submit.classList.toggle('btn-danger', deleting);
        buttons.submit.classList.toggle('btn-primary', !deleting);
        confirmPanel.hidden = false;
        displayPreview(true);
        syncSelection();
        buttons.cancel.focus();
    }

    function closeConfirmation() {
        confirmation = null;
        confirmPanel.hidden = true;
        displayPreview(false);
        syncSelection();
    }

    async function submitSelection() {
        if (busy || confirmation === null) {
            return;
        }
        const selection = {folders: [], items: [], kbs: []};
        for (const input of selectionInputs()) {
            if (input.checked) {
                selection[input.dataset.section].push(Number(input.value));
            }
        }
        const {folders, items, kbs} = selection;
        if (folders.length + items.length + kbs.length === 0) {
            return;
        }
        const deleting = confirmation.action === 'delete';
        busy = true;
        syncSelection();
        buttons.cancel.disabled = true;
        buttons.preview.disabled = true;
        operationStatus.textContent = deleting ? messages.purging_in_progress : messages.in_progress;
        const requests = [];
        if (folders.length + items.length > 0) {
            requests.push(postQuery(utilitiesUrl, deleting ? 'delete_selected_objects' : 'restore_selected_objects', {folders, items}));
        }
        if (kbs.length > 0) {
            requests.push(postQuery(kbUrl, deleting ? 'purge_deleted_kbs' : 'restore_deleted_kbs', {ids: kbs}));
        }
        const results = await Promise.allSettled(requests);
        operationStatus.textContent = '';
        closeConfirmation();
        buttons.cancel.disabled = false;
        buttons.preview.disabled = false;
        // A failed or lost response can follow a committed change. Always reload the real list.
        await reloadLists();

        const failures = results.filter(result => result.status === 'rejected');
        if (failures.length > 0) {
            const errors = [...new Set(failures.map(result => result.reason.message))];
            const title = failures.length < results.length ? messages.recycled_bin_partial_result : messages.error;
            toastr.error(errors.map(htmlEncode).join('<br>'), htmlEncode(title), resultToastOptions);
        } else {
            toastr.success(htmlEncode(messages.done), '', resultToastOptions);
        }
        buttons.refresh.focus();
    }

    bin.addEventListener('change', event => {
        if (event.target === selectAll) {
            for (const input of selectionInputs()) {
                input.checked = selectAll.checked;
            }
        }
        if (event.target === selectAll || event.target.matches('.recycled-bin-select')) {
            syncSelection();
        }
    });

    bin.addEventListener('click', event => {
        const button = event.target.closest('[data-bin-action]');
        if (!button) {
            const row = event.target.closest('tbody tr');
            const checkbox = row?.querySelector('.recycled-bin-select');
            if (checkbox && event.target !== checkbox && !checkbox.disabled) {
                checkbox.click();
            }
            return;
        }
        if (button.disabled || busy) {
            return;
        }

        switch (button.dataset.binAction) {
            case 'restore':
            case 'delete':
                openConfirmation(button.dataset.binAction);
                break;
            case 'cancel': {
                const action = confirmation.action;
                closeConfirmation();
                buttons[action].focus();
                break;
            }
            case 'preview':
                confirmation.selectedOnly = !confirmation.selectedOnly;
                displayPreview(confirmation.selectedOnly);
                break;
            case 'submit':
                void submitSelection();
                break;
            case 'refresh':
                void reloadLists();
                break;
        }
    });

    void reloadLists();
});
</script>
