'use strict';

/**
 * Unit tests for the pure helpers behind the Bulk Convert UI.
 */

const test = require('node:test');
const assert = require('node:assert');

const utils = require('../../lib/options/js/bulk-convert-state.js');

test('parseEnvelope accepts a successful payload', () => {
    const result = utils.parseEnvelope({
        success: true,
        data: { job: { status: 'running' }, results: [] },
    });

    assert.strictEqual(result.kind, 'ok');
    assert.strictEqual(result.data.job.status, 'running');
});

test('parseEnvelope surfaces a string error', () => {
    const result = utils.parseEnvelope({ success: false, data: 'No job found' });

    assert.strictEqual(result.kind, 'retry');
    assert.strictEqual(result.message, 'No job found');
});

test('parseEnvelope treats fatal and restart errors as fatal', () => {
    const fatal = utils.parseEnvelope({
        success: false,
        data: { message: 'nonce expired', fatal: true },
    });
    assert.strictEqual(fatal.kind, 'fatal');
    assert.strictEqual(fatal.message, 'nonce expired');

    const restart = utils.parseEnvelope({
        success: false,
        data: { message: 'settings changed', fatal: true, restart: true },
    });
    assert.strictEqual(restart.kind, 'fatal');
    assert.strictEqual(restart.restart, true);
});

test('parseEnvelope marks a locked job as busy', () => {
    const result = utils.parseEnvelope({
        success: false,
        data: { message: 'Another request is running', busy: true },
    });

    assert.strictEqual(result.kind, 'busy');
});

test('parseEnvelope turns a transport error into a retry', () => {
    const result = utils.parseEnvelope({
        requestError: true,
        requestStatus: 'timeout',
        httpStatus: 500,
    });

    assert.strictEqual(result.kind, 'retry');
    assert.match(result.message, /timeout/);
    assert.match(result.message, /HTTP 500/);
});

test('parseEnvelope never throws on garbage', () => {
    const values = [null, undefined, '', 'nope', 42, [], {}, { success: true }, { success: true, data: 3 }];
    for (const value of values) {
        const result = utils.parseEnvelope(value);
        assert.notStrictEqual(result.kind, 'ok');
        assert.strictEqual(typeof result.message, 'string');
    }
});

test('formatBytes picks a readable unit', () => {
    assert.strictEqual(utils.formatBytes(999), '999 bytes');
    assert.strictEqual(utils.formatBytes(20480), '20 KB');
    assert.strictEqual(utils.formatBytes(2 * 1024 * 1024), '2 MB');
    assert.strictEqual(utils.formatBytes('nope'), '0 bytes');
});

test('formatReduction guards against zero and missing sizes', () => {
    assert.strictEqual(utils.formatReduction(0, 0), null);
    assert.strictEqual(utils.formatReduction(1000, 0), null);
    assert.strictEqual(utils.formatReduction(1000, 250).percent, 75);
    assert.match(utils.formatReduction(1000, 250).text, /75%/);
});

test('formatLibraryStatus adjusts convert runs by conversions after the scan', () => {
    const text = utils.formatLibraryStatus({
        mode: 'convert',
        counters: { converted: 20 },
        library: { images: 33, converted: 0, missing: 33 },
    });

    assert.match(text, /33 images/);
    assert.match(text, /20 with WebP/);
    assert.match(text, /13 missing/);
});

test('formatLibraryStatus does not adjust reconvert runs', () => {
    const text = utils.formatLibraryStatus({
        mode: 'reconvert',
        counters: { converted: 20 },
        library: { images: 33, converted: 30, missing: 3 },
    });

    assert.match(text, /30 with WebP/);
    assert.match(text, /3 missing/);
});

test('formatLibraryStatus names the selected image types', () => {
    const text = utils.formatLibraryStatus({
        mode: 'reconvert',
        imageTypes: 2,
        counters: { converted: 1 },
        library: { images: 5, converted: 4, missing: 1 },
    });

    assert.match(text, /Library \(PNG\): 5 images/);
});

test('formatLibraryStatus is empty without a scan', () => {
    assert.strictEqual(utils.formatLibraryStatus({}), '');
    assert.strictEqual(utils.formatLibraryStatus({ library: { images: 0 } }), '');
});

test('getRetryDelay backs off and is capped', () => {
    assert.strictEqual(utils.getRetryDelay(1), 1000);
    assert.strictEqual(utils.getRetryDelay(2), 2000);
    assert.strictEqual(utils.getRetryDelay(3), 4000);
    assert.strictEqual(utils.getRetryDelay(4), 8000);
    assert.strictEqual(utils.getRetryDelay(5), 10000);
    assert.strictEqual(utils.getRetryDelay(50), 10000);
});

test('appendLog keeps only the last LOG_MAX lines', () => {
    let lines = [];
    for (let i = 0; i < utils.LOG_MAX + 10; i++) {
        lines = utils.appendLog(lines, ['line ' + i]);
    }

    assert.strictEqual(lines.length, utils.LOG_MAX);
    assert.strictEqual(lines[lines.length - 1], 'line ' + (utils.LOG_MAX + 9));
    assert.strictEqual(lines[0], 'line 10');
});
