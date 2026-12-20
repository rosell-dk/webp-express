'use strict';

/**
 * Behaviour tests for the Bulk Convert browser loop (#651).
 *
 * bulk-convert.js is a plain browser script, so it is loaded into a Node vm
 * with a minimal fake DOM/jQuery. This pins the actual regression: a failed
 * request must be retried, then skipped, and the queue must continue. Before
 * the fix the second JSON.parse threw and no further request was made.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const responseUtils = require('../../lib/options/js/bulk-convert-response.js');

const SCRIPT_PATH = path.join(__dirname, '../../lib/options/js/bulk-convert.js');
const SCRIPT = fs.readFileSync(SCRIPT_PATH, 'utf8');

function makeElement() {
    return {
        innerHTML: '',
        innerText: '',
        style: {},
        appendChild(child) {
            this.innerHTML += child.innerHTML;
        },
    };
}

function createPage(groups) {
    const elements = {
        bulkconvertcontent: makeElement(),
        bulkconvertlog: makeElement(),
        bulkPauseResumeBtn: makeElement(),
    };
    const timers = [];
    const requests = [];
    const window = {
        webpExpress: { 'ajax-nonces': { convert: 'nonce' } },
        webpexpress_bulkconvert: {
            groups,
            groupPointer: 0,
            filePointer: 0,
            paused: false,
            webpTotalFilesize: 0,
            orgTotalFilesize: 0,
        },
        webpexpressBulkConvertResponse: responseUtils,
    };
    const context = {
        window,
        document: {
            getElementById: (id) => elements[id] || null,
            createElement: () => makeElement(),
        },
        jQuery: {
            ajax: (options) => {
                requests.push(options);
            },
        },
        ajaxurl: '/wp-admin/admin-ajax.php',
        webpexpress_escapeHTML: (value) => String(value),
        setTimeout: (fn) => {
            timers.push(fn);
        },
        console,
    };

    vm.createContext(context);
    vm.runInContext(SCRIPT, context);

    return {
        context,
        elements,
        requests,
        window,
        runTimers() {
            while (timers.length > 0) {
                timers.shift()();
            }
        },
    };
}

test('a failed request is retried, then skipped, and the run continues', () => {
    const page = createPage([
        { groupName: 'g', root: '/uploads', files: ['bad.jpg', 'good.jpg'] },
    ]);

    page.context.convertNextInBulkQueue();
    assert.strictEqual(page.requests.length, 1);

    // Fail the first file on every attempt: the initial one plus two retries.
    for (let attempt = 1; attempt <= 3; attempt++) {
        const request = page.requests.shift();
        assert.ok(request, 'attempt ' + attempt + ' should issue a request');
        assert.strictEqual(request.data.filename, '/uploads/bad.jpg');
        request.error({ status: 500 }, 'error');
        page.runTimers();
    }

    // After giving up on bad.jpg the queue moved on and asked for good.jpg.
    assert.strictEqual(page.window.webpexpress_bulkconvert.filePointer, 1);
    assert.strictEqual(page.requests.length, 1);
    assert.strictEqual(page.requests[0].data.filename, '/uploads/good.jpg');
    assert.match(page.elements.bulkconvertlog.innerHTML, /Giving up on this file/);
});

test('a per-file failure is logged and the next file is requested', () => {
    const page = createPage([
        { groupName: 'g', root: '/uploads', files: ['a.jpg', 'b.jpg'] },
    ]);

    page.context.convertNextInBulkQueue();
    const request = page.requests.shift();
    request.success(JSON.stringify({ success: false, msg: 'Could not convert' }));

    assert.strictEqual(page.window.webpexpress_bulkconvert.filePointer, 1);
    assert.strictEqual(page.requests.length, 1);
    assert.strictEqual(page.requests[0].data.filename, '/uploads/b.jpg');
    assert.match(page.elements.bulkconvertlog.innerHTML, /Could not convert/);
});

test('a successful response accumulates sizes and advances', () => {
    const page = createPage([
        { groupName: 'g', root: '/uploads', files: ['a.jpg', 'b.jpg'] },
    ]);

    page.context.convertNextInBulkQueue();
    const request = page.requests.shift();
    request.success(JSON.stringify({
        success: true,
        'filesize-original': 1000,
        'filesize-webp': 250,
        'destination-path': '/uploads/a.jpg.webp',
        'destination-url': 'https://example.com/uploads/a.jpg.webp',
    }));

    const bulkInfo = page.window.webpexpress_bulkconvert;
    assert.strictEqual(bulkInfo.filePointer, 1);
    assert.strictEqual(bulkInfo.orgTotalFilesize, 1000);
    assert.strictEqual(bulkInfo.webpTotalFilesize, 250);
    assert.strictEqual(page.requests.length, 1);
});

test('an expired nonce stops the run cleanly instead of hanging', () => {
    const page = createPage([
        { groupName: 'g', root: '/uploads', files: ['a.jpg', 'b.jpg'] },
    ]);

    page.context.convertNextInBulkQueue();
    const request = page.requests.shift();
    request.success(JSON.stringify({
        success: false,
        msg: 'The security nonce has expired.',
        stop: true,
    }));

    assert.strictEqual(page.requests.length, 0);
    assert.strictEqual(page.window.webpexpress_bulkconvert.filePointer, 0);
    assert.strictEqual(page.elements.bulkPauseResumeBtn.style.display, 'none');
    assert.match(page.elements.bulkconvertlog.innerHTML, /nonce has expired/);
});

test('a paused run does not start the retry', () => {
    const page = createPage([
        { groupName: 'g', root: '/uploads', files: ['a.jpg', 'b.jpg'] },
    ]);

    page.context.convertNextInBulkQueue();
    const request = page.requests.shift();
    page.window.webpexpress_bulkconvert.paused = true;
    request.error({ status: 0 }, 'timeout');
    page.runTimers();

    assert.strictEqual(page.requests.length, 0);
    assert.match(page.elements.bulkconvertlog.innerHTML, /on pause/);
    assert.doesNotMatch(page.elements.bulkconvertlog.innerHTML, /NaN/);
});

test('pausing after a conversion does not double-count the sizes', () => {
    const page = createPage([
        { groupName: 'g', root: '/uploads', files: ['a.jpg', 'b.jpg'] },
    ]);

    page.context.convertNextInBulkQueue();
    const request = page.requests.shift();
    page.window.webpexpress_bulkconvert.paused = true;
    request.success(JSON.stringify({
        success: true,
        'filesize-original': 1000,
        'filesize-webp': 250,
    }));

    const bulkInfo = page.window.webpexpress_bulkconvert;
    assert.strictEqual(bulkInfo.orgTotalFilesize, 1000);
    assert.strictEqual(bulkInfo.webpTotalFilesize, 250);
    assert.match(page.elements.bulkconvertlog.innerHTML, /on pause/);
    assert.doesNotMatch(page.elements.bulkconvertlog.innerHTML, /NaN/);
});
