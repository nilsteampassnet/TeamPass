/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (C) 2009-2026 Teampass.net
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const test = require('node:test');
const { createContext, runInContext } = require('node:vm');

const page = readFileSync(resolve(__dirname, '../../public/install/upgrade.php'), 'utf8');

function loadWizard() {
    const functions = [
        'requestWizardCheckpoint', 'showWizardBlocked', 'manageUpgradeScripts', 'continueUpgrade',
        'offerWizardRestart', 'restartWizardUpgrade', 'runUpdate', 'upgradeParseAjaxResponse', 'upgradeAjaxFailure',
    ].map((name) => page.match(new RegExp(`^function ${name}\\([^]*?^}`, 'm'))[0]);
    let notice;
    const statusRequests = [];
    const writes = [];
    const timers = [];
    let restartAction;
    let restartHidden = true;
    let restartDisabled = true;
    const modalActions = [];
    let submitted = false;
    let step;
    let target;
    let content = '';
    let userMigrations = 0;
    const view = {
        length: 1,
        html(value) { if (value === undefined) return content; content = value; return this; },
        text() { return this; },
        removeClass() { return this; },
        addClass() { return this; },
        prepend() { return this; },
        append() { return this; },
        prop() { return this; },
        trigger() { return this; },
        remove() { return this; },
        data(name, value) { target = value; return this; },
        val() { return ''; },
    };
    const restartButton = {
        data(name, value) {
            if (value === undefined) return restartAction;
            restartAction = value;
            return this;
        },
        toggleClass(name, hidden) { restartHidden = hidden; return this; },
        prop(name, disabled) { restartDisabled = disabled; return this; },
    };
    const jquery = (selector) => {
        if (selector === '<div>') {
            return {
                ...view,
                text(value) { return { ...view, html: () => value.replaceAll('&', '&amp;').replaceAll('<', '&lt;') }; },
            };
        }
        if (selector === '#wizard_restart') return restartButton;
        if (selector === '#wizard_restart_modal') return { modal: (action) => modalActions.push(action) };
        if (selector === '#upgrade_csrf') return { val: () => 'csrf' };
        if (selector === '#upgrade_status_proof') return { val: () => 'status-proof' };
        if (selector === '#step') return { val: (value) => { step = value; } };
        if (selector === '#wizard_waiting') return { ...view, length: 0 };
        return view;
    };
    jquery.post = (file, data, success) => {
        const write = { file, data, success };
        writes.push(write);
        return { fail(callback) { write.failure = callback; } };
    };
    jquery.ajax = (options) => {
        const request = { options };
        statusRequests.push(request);
        return { done(callback) { request.success = callback; return this; }, fail(callback) { request.failure = callback; } };
    };
    const context = createContext({
        $: jquery,
        alertify: {
            error(message) { notice = message; return this; },
            success() { return this; },
            dismissOthers() { return this; },
        },
        createRandomId: () => 'test',
        getTime: () => '',
        updateProgressBar() {},
        migrateUsersToV3() { userMigrations++; },
        document: { install: { submit: () => { submitted = true; } } },
        setTimeout: (callback) => timers.push(callback),
        wizardStatusChecks: 0,
        wizardWriteRetries: 0,
    });
    runInContext(functions.join('\n'), context);
    return {
        context, notice: () => notice, content: () => content, statusRequests, writes, timers,
        userMigrations: () => userMigrations, modalActions,
        restartControl: () => ({ hidden: restartHidden, disabled: restartDisabled }),
        nextPage: () => submitted ? step : undefined, nextTarget: () => target,
    };
}

const migration = {
    state: 'ready', phase: 'manifest', file: 'upgrade_run_3.2.4.php', operation: 'user_id',
    index: 25, start: 0, total: 27, batch: 1, revision: 'a'.repeat(32),
};
const categories = {
    ...migration, phase: 'categories', file: 'upgrade_ajax.php', operation: 'category update', index: 27,
};

test('reports transport, HTTP and malformed responses with their migration context', () => {
    const wizard = loadWizard();
    const cases = [
        [0, 'error', /No HTTP response was available/],
        [0, 'timeout', /timed out/],
        [0, 'abort', /cancelled/],
        [504, 'error', /HTTP 504/],
        [200, 'parsererror', /not a valid upgrade response/],
        [200, 'applicationerror', /TeamPass reported an error/],
    ];
    for (const [status, textStatus, expected] of cases) {
        wizard.context.upgradeAjaxFailure({ status, responseText: 'sensitive body' }, textStatus, '#progress', 'migration.php <batch>');
        assert.match(wizard.notice(), expected);
        assert.match(wizard.notice(), /migration\.php &lt;batch>/);
        assert.doesNotMatch(wizard.notice(), /HTTP 0|sensitive body/);
    }
});

test('a known CSRF configuration failure shows a specific diagnosis without displaying the raw error', () => {
    const wizard = loadWizard();
    const request = { status: 500, responseJSON: [{ code: 'csrf_configuration', error: 'An internal configuration path' }] };
    wizard.context.upgradeAjaxFailure(request, 'error', '#progress', 'upgrade_ajax.php (step5)');
    assert.match(wizard.notice(), /could not refresh its CSRF configuration/);
    assert.match(wizard.notice(), /HTTP 500/);
    assert.doesNotMatch(wizard.notice(), /internal configuration path/);
    assert.doesNotMatch(wizard.content(), /internal configuration path/);
});

test('the operator sees an escaped and bounded error excerpt without a JSON envelope or credentials', () => {
    const wizard = loadWizard();
    const malicious = '<img src=x onerror=alert(1)>' + ' abc'.repeat(110);
    wizard.context.upgradeAjaxFailure({ status: 500, responseText: malicious + '[{"info":"unrelated response data"}]' },
        'error', '#progress', 'migration.php');
    const excerpt = wizard.content().match(/<pre[^>]*>(.*)<\/pre>/)[1];
    assert.match(excerpt, /^&lt;img/);
    assert.doesNotMatch(excerpt, /<img|unrelated response data/);
    assert.equal(excerpt.length, 403);
    wizard.context.upgradeAjaxFailure({ status: 500, responseText: 'password=example' }, 'error', '#progress', 'migration.php');
    assert.doesNotMatch(wizard.content(), /password=example/);
    wizard.context.upgradeAjaxFailure({ status: 500, responseText: 'Server error' }, 'error', '#progress', 'upgrade_ajax.php (step0)');
    assert.doesNotMatch(wizard.content(), /<pre/);
});

test('one running request is polled past the transport retry limit without submitting a second write', () => {
    const wizard = loadWizard();
    wizard.context.manageUpgradeScripts();
    for (let count = 0; count < 7; count++) {
        assert.equal(wizard.statusRequests[count].options.data.upgrade_status_proof, 'status-proof');
        wizard.statusRequests[count].success([{ state: 'busy' }]);
        assert.equal(wizard.writes.length, 0);
        wizard.timers.shift()();
    }
    wizard.statusRequests[7].success([migration]);
    assert.equal(wizard.writes.length, 1);
});

test('only confirming the restart submits the checkpoint, and it can be submitted once', () => {
    const wizard = loadWizard();
    wizard.context.showWizardBlocked({ ...migration, state: 'review', restartRevision: migration.revision }, '#progress');
    assert.deepEqual(wizard.restartControl(), { hidden: false, disabled: false });
    assert.equal(wizard.writes.length, 0);
    wizard.context.restartWizardUpgrade();
    wizard.context.restartWizardUpgrade();
    assert.equal(wizard.writes.length, 1);
    assert.deepEqual(wizard.modalActions, ['hide']);
    assert.equal(wizard.restartControl().disabled, true);
    assert.equal(wizard.writes[0].data.type, 'wizard_restart');
    assert.equal(wizard.writes[0].data.revision, migration.revision);
    assert.equal(wizard.writes[0].data.upgrade_csrf, 'csrf');
    wizard.writes[0].success([{ error: '', checkpoint: { ...migration, phase: 'conversion' } }]);
    assert.equal(wizard.nextPage(), 3);
});

test('refreshing the checkpoint clears a stale restart before it can be confirmed', () => {
    const wizard = loadWizard();
    wizard.context.offerWizardRestart({ restartRevision: migration.revision }, '#progress');
    wizard.context.offerWizardRestart(null);
    assert.deepEqual(wizard.restartControl(), { hidden: true, disabled: true });
    wizard.context.restartWizardUpgrade();
    assert.equal(wizard.writes.length, 0);
});

test('a lost restart response consumes the old confirmation', () => {
    const wizard = loadWizard();
    wizard.context.offerWizardRestart({ restartRevision: migration.revision }, '#progress');
    wizard.context.restartWizardUpgrade();
    wizard.writes[0].failure({ status: 0 }, 'error');
    assert.match(wizard.notice(), /restart.*No HTTP response was available/);
    wizard.context.restartWizardUpgrade();
    assert.equal(wizard.writes.length, 1);
});

test('the wizard can return to preparation if a restart stopped there', () => {
    const wizard = loadWizard();
    wizard.context.manageUpgradeScripts();
    wizard.statusRequests[0].success([{ ...migration, phase: 'prepare' }]);
    assert.equal(wizard.nextTarget(), 2);
    assert.equal(wizard.writes.length, 0);
});

test('only a successful category update starts the user migration', () => {
    const wizard = loadWizard();
    wizard.context.runUpdate(categories);
    const request = wizard.writes[0];
    request.failure({ status: 504 }, 'error');
    wizard.statusRequests[0].success([{ ...categories, state: 'review' }]);
    request.success([{ error: 'Database error' }], 'success', { status: 200 });
    assert.equal(wizard.userMigrations(), 0);
    request.success([{ error: '', checkpoint: { ...categories, phase: 'users', revision: 'b'.repeat(32) } }]);
    assert.equal(wizard.userMigrations(), 1);
});

test('after a gateway timeout the browser checks the server and continues with the confirmed next batch', () => {
    const wizard = loadWizard();
    wizard.context.runUpdate(migration);
    wizard.writes[0].failure({ status: 504 }, 'error');
    assert.equal(wizard.writes.length, 1);
    assert.equal(wizard.statusRequests[0].options.url, 'upgrade_scripts_manager.php');
    const next = { ...migration, index: 26, file: 'upgrade_operations.php', operation: 'sanitize_legacy_setting_entities', revision: 'b'.repeat(32) };
    wizard.statusRequests[0].success([next]);
    assert.equal(wizard.writes.length, 2);
    assert.equal(wizard.writes[1].file, next.file);
    assert.equal(wizard.writes[1].data.revision, next.revision);
});

test('the browser retries the same revision only once and only after a new status check', () => {
    const wizard = loadWizard();
    wizard.context.runUpdate(migration);
    wizard.writes[0].failure({ status: 0 }, 'error');
    wizard.statusRequests[0].success([migration]);
    wizard.writes[1].failure({ status: 0 }, 'error');
    wizard.statusRequests[1].success([migration]);
    assert.equal(wizard.writes.length, 2);
    assert.match(wizard.notice(), /Upgrade paused/);
});
