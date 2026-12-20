'use strict';

/**
 * Unit tests for the pure Bulk Convert response handling.
 *
 * Run with: node --test tests/js
 *
 * The regression these guard: a single failed AJAX request used to throw
 * inside responseCallback() (a second, unguarded JSON.parse), which killed
 * the whole run because the queue was never advanced. See #651.
 */

const test = require('node:test');
const assert = require('node:assert');

const response = require('../../lib/options/js/bulk-convert-response.js');

const { parseConvertResponse, advancePosition, getRetryDelay } = response;

// ---------------------------------------------------------------- requests

test('transport error is retryable, not a crash', () => {
    const result = parseConvertResponse({ requestError: true });
    assert.strictEqual(result.kind, 'retry');
    assert.match(result.message, /request failed/i);
});

test('transport error includes the jQuery status and HTTP status', () => {
    const result = parseConvertResponse({
        requestError: true,
        requestStatus: 'timeout',
        httpStatus: 504,
    });
    assert.strictEqual(result.kind, 'retry');
    assert.match(result.message, /timeout/);
    assert.match(result.message, /HTTP 504/);
});

test('empty response body is retryable', () => {
    assert.strictEqual(parseConvertResponse('').kind, 'retry');
});

test('HTML error page is retryable instead of throwing', () => {
    const result = parseConvertResponse('<html><body>Internal Server Error</body></html>');
    assert.strictEqual(result.kind, 'retry');
    assert.match(result.message, /not valid JSON/);
});

test('malformed JSON is retryable instead of throwing', () => {
    const result = parseConvertResponse('{"success": tru');
    assert.strictEqual(result.kind, 'retry');
});

test('JSON scalars are treated as unexpected responses', () => {
    assert.strictEqual(parseConvertResponse('null').kind, 'retry');
    assert.strictEqual(parseConvertResponse('1').kind, 'retry');
    assert.strictEqual(parseConvertResponse('"ok"').kind, 'retry');
});

test('an object without a success flag is retryable', () => {
    assert.strictEqual(parseConvertResponse({}).kind, 'retry');
    assert.strictEqual(parseConvertResponse([]).kind, 'retry');
});

test('never throws, whatever the server returns', () => {
    const nastyInputs = [
        undefined,
        null,
        42,
        true,
        [],
        {},
        { requestError: true },
        '',
        '{',
        '[object Object]',
        '{"success":false}',
    ];
    for (const input of nastyInputs) {
        assert.doesNotThrow(() => parseConvertResponse(input), 'input: ' + String(input));
    }
});

// ---------------------------------------------------------------- success

test('successful conversion returns sizes, nonce and destination', () => {
    const result = parseConvertResponse(JSON.stringify({
        success: true,
        'filesize-original': 1000,
        'filesize-webp': 400,
        'new-convert-nonce': 'abc123',
        'destination-path': '/uploads/a.jpg.webp',
        'destination-url': 'https://example.com/a.jpg.webp',
    }));

    assert.strictEqual(result.kind, 'converted');
    assert.strictEqual(result.orgSize, 1000);
    assert.strictEqual(result.webpSize, 400);
    assert.strictEqual(result.newNonce, 'abc123');
    assert.strictEqual(result.destinationPath, '/uploads/a.jpg.webp');
    assert.strictEqual(result.destinationUrl, 'https://example.com/a.jpg.webp');
});

test('a jQuery-parsed success object works too', () => {
    const result = parseConvertResponse({ success: true, 'filesize-original': 10, 'filesize-webp': 5 });
    assert.strictEqual(result.kind, 'converted');
});

test('string and missing sizes become finite numbers', () => {
    const withStrings = parseConvertResponse('{"success":true,"filesize-original":"100","filesize-webp":"50"}');
    assert.strictEqual(withStrings.orgSize, 100);
    assert.strictEqual(withStrings.webpSize, 50);

    const missing = parseConvertResponse('{"success":true}');
    assert.strictEqual(missing.orgSize, 0);
    assert.strictEqual(missing.webpSize, 0);
    assert.strictEqual(missing.newNonce, null);
});

// ---------------------------------------------------------------- failures

test('a per-file failure is reported and is not fatal', () => {
    const result = parseConvertResponse(JSON.stringify({
        success: false,
        msg: 'Could not convert',
    }));
    assert.strictEqual(result.kind, 'failed');
    assert.strictEqual(result.message, 'Could not convert');
});

test('wp_send_json_error data string is surfaced', () => {
    const result = parseConvertResponse({
        success: false,
        data: 'Sanitation check failed for "filename" argument',
    });
    assert.strictEqual(result.kind, 'failed');
    assert.strictEqual(result.message, 'Sanitation check failed for "filename" argument');
});

test('wp_send_json_error data object message is surfaced', () => {
    const result = parseConvertResponse({ success: false, data: { message: 'Converter could not be loaded' } });
    assert.strictEqual(result.message, 'Converter could not be loaded');
});

test('a failure without a message still explains itself', () => {
    const result = parseConvertResponse('{"success":false}');
    assert.strictEqual(result.kind, 'failed');
    assert.match(result.message, /did not say why/);
});

test('expired nonce is fatal, not a silent hang', () => {
    const result = parseConvertResponse(JSON.stringify({
        success: false,
        msg: 'The security nonce has expired.',
        stop: true,
    }));
    assert.strictEqual(result.kind, 'fatal');
    assert.match(result.message, /nonce has expired/);
});

// ---------------------------------------------------------------- queue

const groups = [
    { files: ['a.jpg', 'b.jpg'] },
    { files: ['c.jpg'] },
    { files: [] },
    { files: ['d.jpg'] },
];

test('advancePosition moves to the next file in a group', () => {
    const next = advancePosition(groups, 0, 0);
    assert.deepStrictEqual(next, { groupPointer: 0, filePointer: 1, done: false });
});

test('advancePosition moves to the next group after the last file', () => {
    const next = advancePosition(groups, 0, 1);
    assert.deepStrictEqual(next, { groupPointer: 1, filePointer: 0, done: false });
});

test('advancePosition skips empty groups', () => {
    const next = advancePosition(groups, 1, 0);
    assert.deepStrictEqual(next, { groupPointer: 3, filePointer: 0, done: false });
});

test('advancePosition reports done after the last file', () => {
    const next = advancePosition(groups, 3, 0);
    assert.strictEqual(next.done, true);
});

test('advancePosition handles an empty queue', () => {
    assert.deepStrictEqual(advancePosition([], 0, 0), { groupPointer: 0, filePointer: 0, done: true });
});

// ---------------------------------------------------------------- retry

test('retry delay backs off and is capped', () => {
    assert.strictEqual(getRetryDelay(1), 1000);
    assert.strictEqual(getRetryDelay(2), 2000);
    assert.strictEqual(getRetryDelay(3), 4000);
    assert.strictEqual(getRetryDelay(4), 8000);
    assert.strictEqual(getRetryDelay(5), 10000);
    assert.strictEqual(getRetryDelay(50), 10000);
    assert.strictEqual(getRetryDelay(0), 1000);
});
