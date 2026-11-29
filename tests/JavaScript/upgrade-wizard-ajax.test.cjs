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
        'manageUpgradeScripts', 'upgradeParseAjaxResponse', 'upgradeAjaxFailure',
    ].map((name) => page.match(new RegExp(`^function ${name}\\([^]*?^}`, 'm'))[0]);
    let notice;
    let ajaxOptions;
    let userMigrations = 0;
    const view = {
        length: 1,
        html() { return this; },
        text() { return this; },
        removeClass() { return this; },
    };
    const jquery = (selector) => selector === '<div>' ? {
        text(value) { return { html: () => value.replaceAll('<', '&lt;') }; },
    } : view;
    jquery.post = (_url, _data, onSuccess) => {
        onSuccess([{ finish: '1', scriptname: '', parameter: '', total: 27 }]);
        return { fail() {} };
    };
    jquery.ajax = (options) => { ajaxOptions = options; };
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
    });
    runInContext(functions.join('\n'), context);
    return { context, notice: () => notice, ajax: () => ajaxOptions, userMigrations: () => userMigrations };
}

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

test('only a successful category update starts the user migration', () => {
    const wizard = loadWizard();
    wizard.context.manageUpgradeScripts(27);
    const request = wizard.ajax();
    request.error({ status: 504 }, 'error');
    request.success([{ error: 'Database error' }], 'success', { status: 200 });
    request.success([{}], 'success', { status: 200 });
    assert.equal(wizard.userMigrations(), 0);
    request.success([{ error: '' }], 'success', { status: 200 });
    assert.equal(wizard.userMigrations(), 1);
});
