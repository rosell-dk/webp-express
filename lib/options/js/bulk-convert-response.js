/**
 * Pure response handling for Bulk Convert.
 *
 * Kept free of DOM and jQuery so it can be unit tested with Node's built-in
 * test runner (see tests/js). Loaded before bulk-convert.js in the browser.
 */
(function (root) {
    'use strict';

    function toNumber(value) {
        var number = Number(value);
        return isFinite(number) ? number : 0;
    }

    function errorMessage(result) {
        if (typeof result.msg === 'string' && result.msg !== '') {
            return result.msg;
        }
        if (typeof result.message === 'string' && result.message !== '') {
            return result.message;
        }
        var data = result.data;
        if (typeof data === 'string' && data !== '') {
            return data;
        }
        if (data && typeof data === 'object') {
            if (typeof data.msg === 'string' && data.msg !== '') {
                return data.msg;
            }
            if (typeof data.message === 'string' && data.message !== '') {
                return data.message;
            }
        }
        return 'The conversion failed, but the server did not say why.';
    }

    function classifyResult(result) {
        if (result.success === true) {
            return {
                kind: 'converted',
                message: '',
                newNonce: result['new-convert-nonce'] || null,
                orgSize: toNumber(result['filesize-original']),
                webpSize: toNumber(result['filesize-webp']),
                destinationPath: typeof result['destination-path'] === 'string' ? result['destination-path'] : '',
                destinationUrl: typeof result['destination-url'] === 'string' ? result['destination-url'] : '',
            };
        }

        if (result.success === false) {
            var message = errorMessage(result);
            if (result.stop === true) {
                return {
                    kind: 'fatal',
                    message: message,
                };
            }
            return {
                kind: 'failed',
                message: message,
            };
        }

        return {
            kind: 'retry',
            message: 'The server returned an unexpected JSON response.',
        };
    }

    /**
     * Turn one raw convert_file response into a classification:
     *
     *   {kind: 'converted'}  the file was converted
     *   {kind: 'failed'}     the server reported an error for this file
     *   {kind: 'fatal'}      the run must stop (eg expired nonce)
     *   {kind: 'retry'}      the request itself failed; the file may still work
     *
     * Accepts everything jQuery can deliver: a JSON string, an already
     * parsed object (wp_send_json_error), or the {requestError: true}
     * marker from the transport error handler. Never throws.
     */
    function parseConvertResponse(response) {
        if (response && typeof response === 'object' && response.requestError === true) {
            var details = [];
            if (typeof response.requestStatus === 'string' && response.requestStatus !== '') {
                details.push(response.requestStatus);
            }
            if (typeof response.httpStatus === 'number' && response.httpStatus > 0) {
                details.push('HTTP ' + response.httpStatus);
            }
            return {
                kind: 'retry',
                message: 'The request failed' + (details.length ? ' (' + details.join(', ') + ')' : '') + '.',
            };
        }

        if (response && typeof response === 'object') {
            return classifyResult(response);
        }

        if (typeof response === 'string') {
            if (response === '') {
                return {
                    kind: 'retry',
                    message: 'The server returned an empty response.',
                };
            }
            var parsed;
            try {
                parsed = JSON.parse(response);
            } catch (e) {
                return {
                    kind: 'retry',
                    message: 'The server returned a response that is not valid JSON.',
                };
            }
            if (!parsed || typeof parsed !== 'object') {
                return {
                    kind: 'retry',
                    message: 'The server returned an unexpected JSON value.',
                };
            }
            return classifyResult(parsed);
        }

        return {
            kind: 'retry',
            message: 'The server returned an unexpected response.',
        };
    }

    /**
     * Move the queue pointer one file forward, skipping empty groups.
     * Returns a new position; the input is not modified.
     */
    function advancePosition(groups, groupPointer, filePointer) {
        var group = groupPointer;
        var file = filePointer + 1;

        while (group < groups.length && file >= groups[group].files.length) {
            group++;
            file = 0;
        }

        if (group >= groups.length) {
            file = 0;
        }

        return {
            groupPointer: group,
            filePointer: file,
            done: group >= groups.length,
        };
    }

    /**
     * Delay before retrying a failed request. attempt is the 1-based number
     * of the attempt that just failed: 1 s, 2 s, 4 s, 8 s, capped at 10 s.
     */
    function getRetryDelay(attempt) {
        var delay = 1000 * Math.pow(2, Math.max(0, attempt - 1));
        return Math.min(10000, delay);
    }

    var api = {
        parseConvertResponse: parseConvertResponse,
        advancePosition: advancePosition,
        getRetryDelay: getRetryDelay,
    };

    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    } else {
        root.webpexpressBulkConvertResponse = api;
    }
}(typeof window !== 'undefined' ? window : this));
