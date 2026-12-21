'use strict';

/**
 * Behaviour tests for the Bulk Convert tick loop.
 *
 * bulk-convert.js is a plain browser script. It is loaded into a Node vm with
 * a fake DOM and a fake transport (window.webpexpressBulkConvertTransport), so
 * the whole loop can be driven without a browser or network.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const stateUtils = require('../../lib/options/js/bulk-convert-state.js');

const SCRIPT_PATH = path.join(__dirname, '../../lib/options/js/bulk-convert.js');
const SCRIPT = fs.readFileSync(SCRIPT_PATH, 'utf8');

function makeElement() {
    return {
        innerHTML: '',
        textContent: '',
        className: '',
        checked: true,
        style: {},
        childNodes: [],
        firstChild: null,
        handlers: {},
        addEventListener(event, handler) {
            this.handlers[event] = handler;
        },
        appendChild(child) {
            this.childNodes.push(child);
            this.firstChild = this.childNodes[0];
        },
        removeChild(child) {
            const index = this.childNodes.indexOf(child);
            if (index >= 0) {
                this.childNodes.splice(index, 1);
            }
            this.firstChild = this.childNodes[0] || null;
        },
    };
}

function createPage() {
    const elements = {};
    const requests = [];
    const timers = [];
    const alerts = [];

    const window = {
        webpExpress: { 'ajax-nonces': { 'bulk-job': 'nonce-1' } },
        webpexpressBulkConvertState: stateUtils,
        webpexpressBulkConvertTransport(command, extra, callback) {
            requests.push({ command, extra, callback });
        },
        openDasPopup() {},
        confirm() {
            return true;
        },
        alert(message) {
            alerts.push(message);
        },
        setTimeout(fn) {
            timers.push(fn);
        },
    };

    const document = {
        documentElement: { clientWidth: 1200, clientHeight: 900 },
        getElementById(id) {
            if (!elements[id]) {
                elements[id] = makeElement();
            }
            return elements[id];
        },
        createElement() {
            return makeElement();
        },
    };

    const context = { window, document, console };
    vm.createContext(context);
    vm.runInContext(SCRIPT, context);

    return {
        window,
        elements,
        requests,
        timers,
        alerts,
        respond(envelope) {
            const request = requests.shift();
            assert.ok(request, 'expected a pending request');
            request.callback(envelope);
            return request;
        },
        element(id) {
            return document.getElementById(id);
        },
        click(id) {
            elements[id].handlers.click();
        },
        runTimers() {
            while (timers.length > 0) {
                timers.shift()();
            }
        },
        logText() {
            return elements.bulkconvertlog.childNodes.map((node) => node.textContent).join('\n');
        },
    };
}

function job(overrides) {
    const base = {
        id: 'job-1',
        status: 'running',
        mode: 'convert',
        imageTypes: 3,
        counters: { found: 0, converted: 0, failed: 0, skipped: 0 },
        sizes: { original: 0, webp: 0 },
        pending: 0,
        failures: [],
        lastError: null,
        updated: 0,
    };
    return Object.assign(base, overrides || {});
}

function startJob(page) {
    page.window.webpexpressBulkConvert.open('convert');
    page.respond({ success: true, data: { job: null, nonce: 'nonce-2' } });
    page.click('bulkStartBtn');
    page.respond({ success: true, data: { job: job(), nonce: 'nonce-3' } });
}

test('opening the popup asks for the current job status', () => {
    const page = createPage();

    page.window.webpexpressBulkConvert.open('convert');

    assert.strictEqual(page.requests.length, 1);
    assert.strictEqual(page.requests[0].command, 'status');
});

test('a finished job stops ticking and logs each result', () => {
    const page = createPage();
    startJob(page);

    assert.strictEqual(page.requests[0].command, 'tick');
    page.respond({
        success: true,
        data: {
            job: job({ counters: { found: 1, converted: 1, failed: 0, skipped: 0 } }),
            results: [{ file: 'a.jpg', success: true, original: 1000, webp: 250, message: '' }],
            nonce: 'nonce-4',
        },
    });

    // Still running: the loop asks for the next tick.
    assert.strictEqual(page.requests[0].command, 'tick');
    page.respond({
        success: true,
        data: { job: job({ status: 'done' }), results: [], nonce: 'nonce-5' },
    });

    assert.strictEqual(page.requests.length, 0);
    assert.match(page.logText(), /Converted a\.jpg/);
    assert.match(page.logText(), /75%/);
});

test('a per-file failure is logged and the loop continues', () => {
    const page = createPage();
    startJob(page);

    page.respond({
        success: true,
        data: {
            job: job({ counters: { found: 1, converted: 0, failed: 1, skipped: 0 } }),
            results: [{ file: 'bad.jpg', success: false, message: 'Memory exhausted' }],
            nonce: 'nonce-4',
        },
    });

    assert.strictEqual(page.requests[0].command, 'tick');
    assert.match(page.logText(), /Failed bad\.jpg: Memory exhausted/);
});

test('a failed tick is retried with backoff and then continues', () => {
    const page = createPage();
    startJob(page);

    page.respond({ requestError: true, requestStatus: 'timeout' });

    assert.strictEqual(page.requests.length, 0);
    assert.strictEqual(page.timers.length, 1);
    assert.match(page.logText(), /Retrying in 1 s/);

    page.runTimers();
    assert.strictEqual(page.requests[0].command, 'tick');

    page.respond({
        success: true,
        data: { job: job({ status: 'done' }), results: [], nonce: 'nonce-5' },
    });
    assert.strictEqual(page.requests.length, 0);
});

test('a busy job is retried instead of failing', () => {
    const page = createPage();
    startJob(page);

    page.respond({
        success: false,
        data: { message: 'Another request is running', busy: true },
    });

    assert.strictEqual(page.timers.length, 1);
    page.runTimers();
    assert.strictEqual(page.requests[0].command, 'tick');
});

test('a fatal response stops the loop with the server message', () => {
    const page = createPage();
    startJob(page);

    page.respond({
        success: false,
        data: { message: 'The security nonce has expired.', fatal: true },
    });

    assert.strictEqual(page.requests.length, 0);
    assert.match(page.logText(), /nonce has expired/);
});

test('a restart response stops the loop and keeps the message', () => {
    const page = createPage();
    startJob(page);

    page.respond({
        success: false,
        data: { message: 'The settings changed since this job started.', fatal: true, restart: true },
    });

    assert.strictEqual(page.requests.length, 0);
    assert.match(page.logText(), /settings changed/);
});

test('a stale job response stops the loop', () => {
    const page = createPage();
    startJob(page);

    page.respond({
        success: true,
        data: { job: null, results: [], stale: true, nonce: 'nonce-9' },
    });

    assert.strictEqual(page.requests.length, 0);
    assert.match(page.logText(), /replaced by another session/);
});

test('reconvert refuses to start without an image type', () => {
    const page = createPage();
    page.window.webpexpressBulkConvert.open('reconvert');
    page.respond({ success: true, data: { job: null, nonce: 'nonce-2' } });

    page.elements.bulkTypeJpeg = page.element('bulkTypeJpeg');
    page.elements.bulkTypePng = page.element('bulkTypePng');
    page.elements.bulkTypeJpeg.checked = false;
    page.elements.bulkTypePng.checked = false;
    page.click('bulkStartBtn');

    assert.strictEqual(page.requests.length, 0);
    assert.strictEqual(page.alerts.length, 1);
});
