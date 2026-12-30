<?php

namespace WebPExpress;

/*
Displays the result of diagnosing conversion failures reported by the
standalone conversion scripts (#687).

ConversionErrorRecovery::processFlagsIfExists() records what it found in the
"webp-express-conversion-problem-event" site option and queues this message.
The event data is read here at display time, so the notice always reflects
the latest event - and re-adding the id after a dismissal re-queues it.
*/

$msgId = ConversionErrorRecovery::MESSAGE_ID;

$event = ConversionErrorRecovery::getEvent();
if (!is_array($event)) {
    // Nothing to report after all - remove the message so it is not run again
    DismissableGlobalMessages::dismissMessage($msgId);
    return;
}

$parts = [];

if (!empty($event['paused-converters']) && is_array($event['paused-converters'])) {
    $parts[] = 'These conversion methods were temporarily paused after repeated failures: <b>' .
        esc_html(implode(', ', $event['paused-converters'])) . '</b>. They will be tried again automatically after an hour, ' .
        'or you can enable them again on the settings page.';
}
if (!empty($event['delivery-disabled'])) {
    $parts[] = 'No working conversion method remains, so on-demand conversion has been turned off to avoid broken image requests. ' .
        'Existing converted WebP images are still served directly; original images are served where no converted image exists. ' .
        'Fix or enable a conversion method in the settings and re-enable the redirection options to turn it back on.';
}
if (!empty($event['alter-html-option-changed'])) {
    $parts[] = 'The Alter HTML option that references WebP images that have not been converted yet ' .
        '("Reference webps that haven\'t been converted yet") has been turned off, so HTML will not reference ' .
        'WebP files that do not exist.';
}
if (!empty($event['delivery-disabled']) || !empty($event['alter-html-option-changed'])) {
    $parts[] = 'If you use a caching plugin, please invalidate the page cache so cached pages stop referencing ' .
        'WebP files that cannot be generated.';
}

if (count($parts) == 0) {
    DismissableGlobalMessages::dismissMessage($msgId);
    return;
}

DismissableGlobalMessages::printDismissableMessage(
    (!empty($event['delivery-disabled']) || !empty($event['paused-converters'])) ? 'error' : 'warning',
    'WebP Express detected a problem with image conversion:<br>' . implode('<br>', $parts),
    $msgId,
    [
        ['text' => 'Open the WebP Express settings', 'redirect-to-settings' => true],
    ]
);
