/**
 * Bulk Convert / Bulk Reconvert UI.
 *
 * Drives the server-owned job through repeated tick requests and renders one
 * of five screens: start, interrupted (same mode), cross-mode (another mode's
 * unfinished job), running and finished.
 *
 * All dynamic text is written with textContent; innerHTML is only used for the
 * static shell below.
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

    var DESCRIPTIONS = {
        convert: {
            short: [
                'Bulk Convert converts the JPEG and PNG images in your library to WebP, using the conversion settings you have saved.',
                'The work runs as a job on the server, and its progress is stored there. If a run is interrupted, open Bulk Convert again and continue from where it stopped.',
                'Keep this dialog open while the conversion runs. Closing it stops the requests; the job is saved and can be resumed later.'
            ],
            full: [
                'Bulk Convert walks every image root in the selected scope (uploads, themes, plugins and so on), finds JPEG and PNG files that do not have a WebP version yet, and converts them. ',
                'Conversion runs in small batches, so a single request cannot exceed the server time limit. A file that fails is logged and skipped; one bad image does not stop the run. ',
                'You can pause at any time. The batch that is already running finishes first, then the job waits. Resume continues from the saved position. ',
                'Bulk convert is the fastest way to create webps of all your media files. Note that Bulk Convert also converts thumbnails that may never be used, which takes disk space. ',
                'If disk space is important to you, you might prefer instead to redirect image requests to converter, which in effect only makes conversions of the images that are actually used. ',
                'But understand that relying on redirection to converter comes with a risk. If server configuration changes in a way so no conversion methods are available, the result will be ',
                'that newly uploaded images becomes broken on website and in Media Library.'
            ]
        },
        reconvert: {
            short: [
                'Bulk Reconvert converts every JPEG and PNG image again, replacing existing WebP files with freshly converted ones.',
                'Progress is stored on the server, so an interrupted run can be resumed later. Keep this dialog open while it runs.',
                'An existing WebP file is only replaced when the new conversion succeeds; a failed reconversion keeps the old file.'
            ],
            full: [
                'Use it after changing quality, encoding or converter settings, or when a converter update should be applied to the files that are already converted.',
                'It walks all image roots in scope, including images that already have a WebP, and converts each selected image again. Use the JPEG/PNG checkboxes to limit it.',
                'Every replacement is written to a temporary file first. The old WebP is only replaced after a successful conversion, so an interrupted or failed run cannot leave you without a working file.',
                'Failures are logged and skipped. Keep the dialog open while it runs; closing it stops the requests but keeps the job on the server.'
            ]
        }
    };

    var ui = {
        mode: 'convert',
        screen: 'start',
        job: null,
        running: false,
        inFlight: false,
        retryAttempt: 0,
        nonce: '',
        log: [],
        moreOpen: false,
        viewLastResult: false,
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

    function formatDate(timestamp) {
        var seconds = Number(timestamp);
        if (!isFinite(seconds) || seconds <= 0) {
            return 'at an unknown time';
        }
        var date = new Date(seconds * 1000);
        if (isNaN(date.getTime())) {
            return 'at an unknown time';
        }
        return date.toLocaleString();
    }

    // ------------------------------------------------------------------
    // Log
    // ------------------------------------------------------------------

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
     * Rebuild the log from the results kept in the job. The kept list is
     * capped, so say so when it does not cover the whole run.
     */
    function seedLogFromJob(job) {
        var recent = job.recentResults || [];
        var counters = job.counters || {};
        var total = (counters.converted || 0) + (counters.failed || 0);

        if (total > recent.length) {
            log('info', 'Showing the last ' + recent.length + ' results only.');
        }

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

    // ------------------------------------------------------------------
    // Rendering
    // ------------------------------------------------------------------

    function renderParagraphs(id, paragraphs) {
        var container = $(id);
        if (!container) {
            return;
        }
        container.innerHTML = '';
        for (var i = 0; i < paragraphs.length; i++) {
            var paragraph = document.createElement('p');
            paragraph.textContent = paragraphs[i];
            container.appendChild(paragraph);
        }
    }

    function renderStartScreen() {
        var description = DESCRIPTIONS[ui.mode] || DESCRIPTIONS.convert;
        renderParagraphs('bulkShortDescription', description.short);
        renderParagraphs('bulkFullDescription', description.full);

        setDisplay('bulkFullDescription', ui.moreOpen ? 'block' : 'none');
        setText('bulkMoreBtn', ui.moreOpen ? 'Less' : 'More');
        setDisplay('bulkTypeFilter', ui.mode === 'reconvert' ? 'block' : 'none');
        setText('bulkStartBtn', ui.mode === 'reconvert' ? 'Start bulk reconversion' : 'Start bulk conversion');

        var job = ui.job;
        var finished = job && (job.status === 'done' || job.status === 'stopped');

        setDisplay('bulkLastRun', finished ? 'block' : 'none');
        setDisplay('bulkViewLastBtn', finished ? 'inline-block' : 'none');
        setText('bulkViewLastBtn', ui.viewLastResult ? 'Hide last result' : 'View last result');

        if (finished) {
            setText(
                'bulkLastRun',
                utils.modeLabel(job.mode) + ' was last run ' + formatDate(job.updated) + '.'
            );
        }
    }

    function renderInterruptedScreen() {
        var job = ui.job;
        if (!job) {
            return;
        }
        var paused = (job.status === 'paused');
        setText(
            'bulkInterruptedText',
            'The last ' + utils.modeLabel(job.mode) + ' run was ' +
                (paused ? 'paused' : 'interrupted') + '. ' +
                'Press Resume to continue, or Start over.'
        );
    }

    function renderCrossModeScreen() {
        var job = ui.job;
        if (!job) {
            return;
        }
        var other = utils.modeLabel(job.mode);
        setText(
            'bulkCrossModeText',
            'A ' + other + ' job is unfinished (' + utils.statusText(job.status) + '). ' +
                'Abort it to start ' + utils.modeLabel(ui.mode) + ', or close this dialog.'
        );
        setText('bulkAbortOtherBtn', 'Abort ' + other);
    }

    function renderRunScreen() {
        var job = ui.job;
        var status = job ? job.status : '';
        var isRunning = ui.running && status === 'running';
        var active = job && (status === 'running' || status === 'paused');

        var fill = $('bulkProgressFill');
        if (fill) {
            fill.className = isRunning ? 'running' : (status === 'done' ? 'done' : '');
        }

        setDisplay('bulkPauseResumeBtn', active ? 'inline-block' : 'none');
        setText('bulkPauseResumeBtn', isRunning ? 'Pause' : 'Resume');
        setDisplay('bulkAbortBtn', (active && ui.mode === 'reconvert') ? 'inline-block' : 'none');
        setDisplay('bulkStartAgainBtn', ui.screen === 'finished' ? 'inline-block' : 'none');
    }

    function render() {
        setText('bulkTitle', utils.modeLabel(ui.mode));

        setDisplay('bulkStartScreen', ui.screen === 'start' ? 'block' : 'none');
        setDisplay('bulkInterruptedScreen', ui.screen === 'interrupted' ? 'block' : 'none');
        setDisplay('bulkCrossModeScreen', ui.screen === 'cross' ? 'block' : 'none');
        setDisplay('bulkRunScreen', (ui.screen === 'running' || ui.screen === 'finished') ? 'block' : 'none');

        if (ui.screen === 'start') {
            renderStartScreen();
        } else if (ui.screen === 'interrupted') {
            renderInterruptedScreen();
        } else if (ui.screen === 'cross') {
            renderCrossModeScreen();
        } else {
            renderRunScreen();
        }

        var showLog = (
            ui.screen === 'running' ||
            ui.screen === 'finished' ||
            (ui.screen === 'start' && ui.viewLastResult)
        );
        setDisplay('bulkconvertlogwrap', showLog ? 'flex' : 'none');
    }

    function screenForJob(job) {
        if (!job) {
            return 'start';
        }
        if (job.status === 'running' || job.status === 'paused') {
            return (job.mode === ui.mode) ? 'interrupted' : 'cross';
        }
        return 'start';
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    function bind(id, handler) {
        var el = $(id);
        if (el && el.addEventListener) {
            el.addEventListener('click', handler);
        }
    }

    function renderShell() {
        bind('bulkMoreBtn', toggleMore);
        bind('bulkViewLastBtn', toggleLastResult);
        bind('bulkStartBtn', start);
        bind('bulkResumeBtn', resume);
        bind('bulkDiscardBtn', discardJob);
        bind('bulkAbortOtherBtn', discardJob);
        bind('bulkCloseOtherBtn', closeDialog);
        bind('bulkPauseResumeBtn', pauseOrResume);
        bind('bulkAbortBtn', abortRun);
        bind('bulkStartAgainBtn', startAgain);
    }

    function open(mode) {
        ui.mode = (mode === 'reconvert') ? 'reconvert' : 'convert';
        ui.screen = 'start';
        ui.job = null;
        ui.running = false;
        ui.inFlight = false;
        ui.retryAttempt = 0;
        ui.moreOpen = false;
        ui.viewLastResult = false;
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

    function closeDialog() {
        if (typeof root.closeDasPopup === 'function') {
            root.closeDasPopup();
        }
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
            ui.screen = screenForJob(ui.job);
            render();
        });
    }

    function toggleMore() {
        ui.moreOpen = !ui.moreOpen;
        render();
    }

    function toggleLastResult() {
        ui.viewLastResult = !ui.viewLastResult;
        if (ui.viewLastResult && ui.log.length === 0 && ui.job) {
            seedLogFromJob(ui.job);
            reportJobEnd();
        }
        render();
    }

    function start() {
        var types = getSelectedTypes();
        if (ui.mode === 'reconvert' && types === 0) {
            root.alert('Select at least one image type (JPEG or PNG).');
            return;
        }
        var extra = {mode: ui.mode};
        if (ui.mode === 'reconvert') {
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
            ui.viewLastResult = false;
            ui.screen = 'running';
            clearLog();

            var startMsg = ui.mode === 'reconvert' ? 'Started Bulk Reconvert' : 'Started Bulk Conversion';
            if (ui.mode === 'reconvert') {
                if (types === 1) {
                    startMsg += ' (PNG)';
                 } else if (types === 2) {
                    startMsg += ' (JPG)';
                 }
            }
            console.log('startMsg', startMsg);
            log('info', startMsg);
                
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
            if (ui.log.length === 0 && ui.job) {
                seedLogFromJob(ui.job);
            }
            if (result.data.job) {
                ui.job = result.data.job;
            }
            ui.running = true;
            ui.screen = 'running';
            log('info', 'Job was resumed by the user');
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
        log('info', 'Job was paused by the user. Pausing after finishing the running batch');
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

    function abortRun() {
        ui.running = false;
        post('stop', {}, function (response) {
            var result = utils.parseEnvelope(response);
            if (result.kind === 'ok') {
                updateNonce(result.data);
                if (result.data.job) {
                    ui.job = result.data.job;
                }
            }
            log('info', 'Job was cancelled by the user');
            ui.screen = 'finished';
            render();
        });
        render();
    }

    function startAgain() {
        ui.screen = 'start';
        ui.viewLastResult = false;
        render();
    }

    function discardJob() {
        post('reset', {}, function (response) {
            var result = utils.parseEnvelope(response);
            if (result.kind !== 'ok') {
                showError(result.message);
                return;
            }
            updateNonce(result.data);
            ui.job = null;
            ui.running = false;
            ui.screen = 'start';
            ui.viewLastResult = false;
            clearLog();
            render();
        });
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
                    ui.running = false;
                    ui.screen = 'finished';
                    log('warn', 'This job was replaced by another session.');
                    render();
                    return;
                }
                handleResults(result.data.results || []);

                if (ui.running && ui.job && ui.job.status === 'running') {
                    tick();
                    return;
                }

                ui.running = false;
                if (!ui.job || ui.job.status === 'done' || ui.job.status === 'stopped') {
                    ui.screen = 'finished';
                    reportJobEnd();
                } else {
                    ui.screen = 'running';
                }
                render();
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
        abortRun: abortRun,
        startAgain: startAgain,
        discardJob: discardJob,
        tick: tick,
    };

    // Entry points used by the settings page markup.
    root.openBulkConvertPopup = function () {
        open('convert');
    };
    root.openBulkReconvertPopup = function () {
        open('reconvert');
    };
}(typeof window !== 'undefined' ? window : this));
