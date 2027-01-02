/**
 * Pure helpers for the Bulk Convert / Bulk Reconvert UI.
 *
 * Kept free of DOM and network code so they can be unit tested with Node's
 * built-in test runner (see tests/js). Loaded before bulk-convert.js.
 */
(function (root) {
    'use strict';

    var LOG_MAX = 200;

    function toNumber(value) {
        var number = Number(value);
        return isFinite(number) ? number : 0;
    }

    /**
     * Classify one response from admin-ajax.php.
     *
     * WordPress wraps our payload as {success: true, data: {...}} or
     * {success: false, data: "message" | {message, fatal, restart, busy}}.
     * The transport error handler passes {requestError: true, ...}.
     *
     * Returns {kind: 'ok'|'busy'|'retry'|'fatal', message, data}.
     * Never throws.
     */
    function parseEnvelope(response) {
        if (!response || typeof response !== 'object') {
            return {
                kind: 'retry',
                message: 'The server returned an empty or unexpected response.',
                data: null,
            };
        }

        if (response.requestError === true) {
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
                data: null,
            };
        }

        var data = response.data;

        if (response.success === true) {
            if (!data || typeof data !== 'object') {
                return {
                    kind: 'retry',
                    message: 'The server reported success but sent no data.',
                    data: null,
                };
            }
            return {kind: 'ok', message: '', data: data};
        }

        var message = 'The server reported an error.';
        if (typeof data === 'string' && data !== '') {
            message = data;
        } else if (data && typeof data === 'object') {
            if (typeof data.message === 'string' && data.message !== '') {
                message = data.message;
            }
            if (data.fatal === true || data.restart === true) {
                return {
                    kind: 'fatal',
                    message: message,
                    restart: data.restart === true,
                    data: data,
                };
            }
            if (data.busy === true) {
                return {kind: 'busy', message: message, data: data};
            }
        }

        return {kind: 'retry', message: message, data: data};
    }

    function formatBytes(bytes) {
        bytes = toNumber(bytes);
        if (bytes < 10000) {
            return Math.round(bytes) + ' bytes';
        }
        if (bytes < 1024 * 1024) {
            return Math.round(bytes / 1024) + ' KB';
        }
        return (Math.round(bytes / (1024 * 1024) * 10) / 10) + ' MB';
    }

    /**
     * Reduction percentage of webp versus original, or null when there is
     * nothing to compare yet.
     */
    function formatReduction(originalSize, webpSize) {
        var original = toNumber(originalSize);
        var webp = toNumber(webpSize);
        if (original <= 0 || webp <= 0) {
            return null;
        }
        var reduction = Math.round((original - webp) / original * 100);
        return {
            percent: reduction,
            text: reduction + '% smaller (' + formatBytes(original) + ' to ' + formatBytes(webp) + ')',
            summaryText: reduction + '% (' + formatBytes(original) + ' => ' + formatBytes(webp) + ')',
        };
    }

    /**
     * Delay before retrying a failed tick. attempt is 1-based: 1 s, 2 s, 4 s,
     * 8 s, capped at 10 s.
     */
    function getRetryDelay(attempt) {
        var delay = 1000 * Math.pow(2, Math.max(0, toNumber(attempt) - 1));
        return Math.min(10000, delay);
    }

    /**
     * Append log entries and keep only the last LOG_MAX lines.
     */
    function appendLog(lines, entries) {
        var next = (lines || []).slice();
        entries = entries || [];
        for (var i = 0; i < entries.length; i++) {
            next.push(entries[i]);
        }
        if (next.length > LOG_MAX) {
            next = next.slice(next.length - LOG_MAX);
        }
        return next;
    }

    function formatCount(value) {
        var number = Math.max(0, Math.round(toNumber(value)));
        return String(number).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }

    /**
     * Library line for the end of a run.
     *
     * The tally is collected while converting, so a successful conversion may
     * have been counted as missing before it happened. For convert mode that
     * delta is applied here; reconvert does not change how many files have a
     * webp.
     */
    function formatLibraryStatus(job) {
        if (!job || !job.library) {
            return '';
        }
        var images = toNumber(job.library.images);
        if (images <= 0) {
            return '';
        }

        var counters = job.counters || {};
        var converted = toNumber(counters.converted);
        var withWebp = toNumber(job.library.converted);
        var missing = toNumber(job.library.missing);

        if (job.mode === 'convert') {
            withWebp = Math.min(images, withWebp + converted);
            missing = Math.max(0, missing - converted);
        }

        var scope = '';
        if (toNumber(job.imageTypes) === 1) {
            scope = ' (JPEG)';
        } else if (toNumber(job.imageTypes) === 2) {
            scope = ' (PNG)';
        }

        return 'Library' + scope + ': ' + formatCount(images) + ' images \u00b7 ' +
            formatCount(withWebp) + ' with WebP \u00b7 ' +
            formatCount(missing) + ' missing.';
    }

    function modeLabel(mode) {
        return mode === 'reconvert' ? 'Bulk Reconvert' : 'Bulk Convert';
    }

    function statusText(status) {
        switch (status) {
            case 'running': return 'in progress';
            case 'paused': return 'paused';
            case 'done': return 'finished';
            case 'stopped': return 'stopped';
        }
        return status || 'unknown';
    }

    var api = {
        LOG_MAX: LOG_MAX,
        parseEnvelope: parseEnvelope,
        formatBytes: formatBytes,
        formatCount: formatCount,
        formatLibraryStatus: formatLibraryStatus,
        formatReduction: formatReduction,
        getRetryDelay: getRetryDelay,
        appendLog: appendLog,
        modeLabel: modeLabel,
        statusText: statusText,
    };

    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    } else {
        root.webpexpressBulkConvertState = api;
    }
}(typeof window !== 'undefined' ? window : this));
