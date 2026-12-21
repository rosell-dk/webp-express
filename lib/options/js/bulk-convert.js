/**
 * Bulk Convert / Bulk Reconvert UI.
 *
 * Drives the server-owned job through repeated tick requests. All dynamic
 * text is written with textContent; innerHTML is only used for the static
 * shell below.
 *
 * The transport can be replaced by setting window.webpexpressBulkConvertTransport
 * to a function (command, extra, callback), which is how the Node tests drive
 * the loop without a browser.
 */
(function (root) {
    'use strict';

    var utils = root.webpexpressBulkConvertState;
    var REQUEST_TIMEOUT_MS = 180000;
    var MAX_TICK_RETRIES = 10;

    var SHELL_HTML =
        '<p id="bulkIntro"></p>' +
        '<div id="bulkTypeFilter" style="display:none;margin:10px 0">' +
            '<label style="margin-right:15px"><input type="checkbox" id="bulkTypeJpeg" checked> JPEG</label>' +
            '<label><input type="checkbox" id="bulkTypePng" checked> PNG</label>' +
        '</div>' +
        '<p>' +
            '<button id="bulkStartBtn" class="button button-primary" type="button">Start</button> ' +
            '<button id="bulkResumeBtn" class="button button-primary" type="button" style="display:none">Resume</button> ' +
            '<button id="bulkStartOverBtn" class="button" type="button" style="display:none">Start over</button>' +
        '</p>' +
        '<div id="bulkProgressWrap" style="display:none">' +
            '<div class="bulk-progress"><div id="bulkProgressFill"></div></div>' +
        '</div>' +
        '<p>' +
            '<button id="bulkPauseResumeBtn" class="button" type="button" style="display:none">Pause</button> ' +
            '<button id="bulkStopBtn" class="button" type="button" style="display:none">Stop</button>' +
        '</p>';

    var ui = {
        mode: 'convert',
        job: null,
        running: false,
        inFlight: false,
        retryAttempt: 0,
        nonce: '',
        log: [],
        endMessageShown: false,
    };

    function $(id) {
        return document.getElementById(id);
    }

    function setText(id, text) {
        var el = $(id);
        if (el) {
            el.textContent = text;
        }
    }

    function setDisplay(id, value) {
        var el = $(id);
        if (el) {
            el.style.display = value;
        }
    }

    function getNonce() {
        if (!ui.nonce && root.webpExpress && root.webpExpress['ajax-nonces']) {
            ui.nonce = root.webpExpress['ajax-nonces']['bulk-job'] || '';
        }
        return ui.nonce;
    }

    function getSelectedTypes() {
        var types = 0;
        var jpeg = $('bulkTypeJpeg');
        var png = $('bulkTypePng');
        if (jpeg && jpeg.checked) {
            types |= 1;
        }
        if (png && png.checked) {
            types |= 2;
        }
        return types;
    }

    function buildBody(command, extra) {
        var body = 'action=webpexpress_bulk_job' +
            '&nonce=' + encodeURIComponent(getNonce()) +
            '&command=' + encodeURIComponent(command);
        extra = extra || {};
        for (var key in extra) {
            if (Object.prototype.hasOwnProperty.call(extra, key)) {
                body += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(extra[key]);
            }
        }
        return body;
    }

    function post(command, extra, callback) {
        if (typeof root.webpexpressBulkConvertTransport === 'function') {
            root.webpexpressBulkConvertTransport(command, extra || {}, callback);
            return;
        }

        var controller = (typeof root.AbortController === 'function') ? new root.AbortController() : null;
        var timer = root.setTimeout(function () {
            if (controller) {
                controller.abort();
            }
        }, REQUEST_TIMEOUT_MS);

        root.fetch(root.ajaxurl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: buildBody(command, extra),
            signal: controller ? controller.signal : undefined,
        }).then(function (response) {
            return response.text();
        }).then(function (text) {
            root.clearTimeout(timer);
            var parsed;
            try {
                parsed = JSON.parse(text);
            } catch (e) {
                parsed = {requestError: true, requestStatus: 'invalid JSON'};
            }
            callback(parsed);
        }).catch(function () {
            root.clearTimeout(timer);
            callback({requestError: true, requestStatus: 'timeout or network error'});
        });
    }

    function updateNonce(data) {
        if (data && typeof data.nonce === 'string' && data.nonce !== '') {
            ui.nonce = data.nonce;
        }
    }

    function clearLog() {
        ui.log = [];
        var container = $('bulkconvertlog');
        if (container) {
            container.innerHTML = '';
        }
    }

    function log(kind, message) {
        ui.log = utils.appendLog(ui.log, [message]);
        var container = $('bulkconvertlog');
        if (!container) {
            return;
        }
        var line = document.createElement('div');
        line.className = 'bulk-log-line bulk-log-' + kind;
        line.textContent = message;
        container.appendChild(line);
        while (container.childNodes.length > utils.LOG_MAX) {
            container.removeChild(container.firstChild);
        }
        container.scrollTop = container.scrollHeight;
    }

    function showError(message) {
        log('error', message);
        render();
    }

    function introText(status) {
        var job = ui.job;
        var active = (status === 'running' || status === 'paused');

        if (job && job.mode !== ui.mode) {
            if (active) {
                return 'A ' + utils.modeLabel(job.mode) + ' job is ' + utils.statusText(status) +
                    '. Resume it, or discard it and start ' + utils.modeLabel(ui.mode) + '.';
            }
            return 'The last job was ' + utils.modeLabel(job.mode) + ' (' + utils.statusText(status) +
                '). Start ' + utils.modeLabel(ui.mode) + ' to run it.';
        }

        if (!job) {
            if (ui.mode === 'reconvert') {
                return 'Reconverts every image, replacing existing WebP files. An existing file is only ' +
                    'replaced when the new conversion succeeds.';
            }
            return 'Converts images that do not have a WebP version yet, using the saved settings.';
        }

        if (status === 'done') {
            return utils.modeLabel(job.mode) + ' finished.' +
                (job.mode === 'convert' ? ' Use "Scan again" to look for new images.' : '');
        }
        if (status === 'paused') {
            return utils.modeLabel(job.mode) + ' is paused. Press Resume to continue.';
        }
        if (status === 'stopped') {
            return utils.modeLabel(job.mode) + ' was stopped. Review the log, or start over.';
        }
        if (ui.running) {
            return utils.modeLabel(job.mode) + ' is running... You can close this dialog; the job can be resumed later.';
        }
        return utils.modeLabel(job.mode) + ' is in progress. Press Resume to continue, or Start over.';
    }

    function render() {
        var job = ui.job;
        var status = job ? job.status : '';
        var isRunning = ui.running && status === 'running';
        var active = job && (status === 'running' || status === 'paused');
        var otherMode = job && job.mode !== ui.mode;

        setText('bulkTitle', utils.modeLabel(ui.mode));
        setText('bulkIntro', introText(status));
        setDisplay('bulkTypeFilter', (!job && ui.mode === 'reconvert') ? 'block' : 'none');
        setDisplay('bulkStartBtn', job ? 'none' : 'inline-block');
        setDisplay('bulkResumeBtn', (job && !isRunning && active) ? 'inline-block' : 'none');
        setText('bulkResumeBtn', otherMode ? ('Resume ' + utils.modeLabel(job.mode)) : 'Resume');
        setDisplay('bulkStartOverBtn', job ? 'inline-block' : 'none');
        setText(
            'bulkStartOverBtn',
            (!active && job && job.mode === 'convert' && status === 'done') ? 'Scan again' : 'Start over'
        );
        setDisplay('bulkProgressWrap', job ? 'block' : 'none');

        if (job) {
            var fill = $('bulkProgressFill');
            if (fill) {
                fill.className = isRunning ? 'running' : (status === 'done' ? 'done' : '');
            }
        }

        setDisplay(
            'bulkPauseResumeBtn',
            (job && (status === 'running' || status === 'paused')) ? 'inline-block' : 'none'
        );
        setText('bulkPauseResumeBtn', isRunning ? 'Pause' : 'Resume');
        setDisplay('bulkStopBtn', isRunning ? 'inline-block' : 'none');
        setDisplay('bulkconvertlogwrap', (ui.log.length || isRunning) ? 'flex' : 'none');
    }

    function bind(id, handler) {
        var el = $(id);
        if (el && el.addEventListener) {
            el.addEventListener('click', handler);
        }
    }

    function renderShell() {
        var content = $('bulkconvertcontent');
        if (content) {
            content.innerHTML = SHELL_HTML;
        }
        bind('bulkStartBtn', start);
        bind('bulkResumeBtn', resume);
        bind('bulkStartOverBtn', startOver);
        bind('bulkPauseResumeBtn', pauseOrResume);
        bind('bulkStopBtn', stop);
    }

    function open(mode) {
        ui.mode = (mode === 'reconvert') ? 'reconvert' : 'convert';
        ui.job = null;
        ui.running = false;
        ui.inFlight = false;
        ui.retryAttempt = 0;
        ui.endMessageShown = false;
        clearLog();
        renderShell();

        var width = Math.min(900, Math.max(320, document.documentElement.clientWidth - 100));
        var height = Math.min(700, Math.max(300, document.documentElement.clientHeight - 80));
        if (typeof root.openDasPopup === 'function') {
            root.openDasPopup('bulkconvertpopup', width, height);
        }

        render();
        loadStatus();
    }

    function loadStatus() {
        post('status', {}, function (response) {
            var result = utils.parseEnvelope(response);
            if (result.kind !== 'ok') {
                showError(result.message);
                return;
            }
            updateNonce(result.data);
            ui.job = result.data.job || null;
            if (ui.job) {
                seedLogFromJob(ui.job);
                reportJobEnd();
            }
            render();
        });
    }

    function start() {
        var types = getSelectedTypes();
        if (ui.mode === 'reconvert' && types === 0) {
            root.alert('Select at least one image type (JPEG or PNG).');
            return;
        }
        var extra = {mode: ui.mode};
        if (ui.mode === 'reconvert') {
            // Convert mode uses the image types from the saved settings.
            extra.imageTypes = types;
        }
        post('start', extra, function (response) {
            var result = utils.parseEnvelope(response);
            if (result.kind !== 'ok') {
                showError(result.message);
                return;
            }
            updateNonce(result.data);
            ui.job = result.data.job;
            ui.running = true;
            ui.retryAttempt = 0;
            ui.endMessageShown = false;
            clearLog();
            log('info', 'Started.');
            render();
            tick();
        });
    }

    function resume() {
        post('resume', {}, function (response) {
            var result = utils.parseEnvelope(response);
            if (result.kind !== 'ok') {
                showError(result.message);
                return;
            }
            updateNonce(result.data);
            if (result.data.job) {
                ui.job = result.data.job;
            }
            ui.running = true;
            render();
            tick();
        });
    }

    function pauseOrResume() {
        if (!ui.running) {
            resume();
            return;
        }

        ui.running = false;
        log('info', 'Pausing after the current request...');
        post('pause', {}, function (response) {
            var result = utils.parseEnvelope(response);
            if (result.kind === 'ok') {
                updateNonce(result.data);
                if (result.data.job) {
                    ui.job = result.data.job;
                }
            }
            render();
        });
        render();
    }

    function stop() {
        ui.running = false;
        post('stop', {}, function (response) {
            var result = utils.parseEnvelope(response);
            if (result.kind === 'ok') {
                updateNonce(result.data);
                if (result.data.job) {
                    ui.job = result.data.job;
                }
            }
            render();
        });
        render();
    }

    function startOver() {
        var active = ui.job && (ui.job.status === 'running' || ui.job.status === 'paused');
        if (active && !root.confirm('Discard the current job and start over?')) {
            return;
        }
        post('reset', {}, function (response) {
            var result = utils.parseEnvelope(response);
            if (result.kind !== 'ok') {
                showError(result.message);
                return;
            }
            updateNonce(result.data);
            ui.job = null;
            ui.running = false;
            clearLog();
            render();
            start();
        });
    }

    function handleResults(results) {
        for (var i = 0; i < results.length; i++) {
            var item = results[i];
            if (item.success) {
                var reduction = utils.formatReduction(item.original, item.webp);
                log('ok', 'Converted ' + item.file + (reduction ? ' (' + reduction.text + ')' : ''));
            } else {
                log('error', 'Failed ' + item.file + ': ' + item.message);
            }
        }
    }

    /**
     * Rebuild the log from the results kept in the job, so reopening the
     * dialog does not look like nothing happened.
     */
    function seedLogFromJob(job) {
        var recent = job.recentResults || [];
        for (var i = 0; i < recent.length; i++) {
            var item = recent[i];
            if (item.success) {
                var reduction = utils.formatReduction(item.original, item.webp);
                log('ok', 'Converted ' + item.file + (reduction ? ' (' + reduction.text + ')' : ''));
            } else {
                log('error', 'Failed ' + item.file + ': ' + item.message);
            }
        }
    }

    /**
     * Explain a finished run instead of leaving an empty log.
     */
    function reportJobEnd() {
        if (ui.endMessageShown || !ui.job || ui.job.status !== 'done') {
            return;
        }
        ui.endMessageShown = true;

        var counters = ui.job.counters || {};
        var converted = counters.converted || 0;
        var failed = counters.failed || 0;

        if (converted === 0 && failed === 0) {
            log('info', ui.job.mode === 'reconvert'
                ? 'Finished: nothing to reconvert.'
                : 'Finished: no unconverted images found.');
        } else {
            var message = 'Finished: ' + utils.formatCount(converted) + ' converted';
            if (failed > 0) {
                message += ', ' + utils.formatCount(failed) + ' failed';
            }
            var sizes = ui.job.sizes || {};
            var reduction = utils.formatReduction(sizes.original, sizes.webp);
            if (reduction) {
                message += '. Reduction: ' + reduction.summaryText;
            }
            log('info', message);
        }

        var libraryText = utils.formatLibraryStatus(ui.job);
        if (libraryText) {
            log('info', libraryText);
        }
    }

    function scheduleRetry(message) {
        ui.retryAttempt++;
        if (ui.retryAttempt > MAX_TICK_RETRIES) {
            ui.running = false;
            log('error', message + ' Giving up. You can resume later.');
            render();
            return;
        }
        var delay = utils.getRetryDelay(ui.retryAttempt);
        log('warn', message + ' Retrying in ' + Math.round(delay / 1000) + ' s...');
        root.setTimeout(function () {
            if (ui.running) {
                tick();
            }
        }, delay);
        render();
    }

    function tick() {
        if (!ui.running || ui.inFlight) {
            return;
        }
        ui.inFlight = true;

        post('tick', {}, function (response) {
            ui.inFlight = false;
            var result = utils.parseEnvelope(response);

            if (result.kind === 'ok') {
                ui.retryAttempt = 0;
                updateNonce(result.data);
                if (result.data.job) {
                    ui.job = result.data.job;
                }
                if (result.data.stale) {
                    // Another tab or session replaced this job.
                    ui.running = false;
                    log('warn', 'This job was replaced by another session. Press Start over to continue.');
                    render();
                    return;
                }
                handleResults(result.data.results || []);
                render();

                if (ui.running && ui.job && ui.job.status === 'running') {
                    tick();
                } else {
                    ui.running = false;
                    reportJobEnd();
                    render();
                }
                return;
            }

            if (result.kind === 'busy' || result.kind === 'retry') {
                scheduleRetry(result.message);
                return;
            }

            ui.running = false;
            log('error', result.message);
            render();
        });
    }

    root.webpexpressBulkConvert = {
        open: open,
        start: start,
        resume: resume,
        pauseOrResume: pauseOrResume,
        stop: stop,
        startOver: startOver,
    };

    // Entry points used by the settings page markup.
    root.openBulkConvertPopup = function () {
        open('convert');
    };
    root.openBulkReconvertPopup = function () {
        open('reconvert');
    };
}(typeof window !== 'undefined' ? window : this));
