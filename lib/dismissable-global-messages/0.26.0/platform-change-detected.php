<?php

namespace WebPExpress;

/*
Displays the result of the platform-change recovery (#659).

The check (EnvironmentCheck::runCheckAndRecover) records what it found in the
"webp-express-platform-change-event" option and queues this message. The event
data is read here at display time, so the notice always reflects the latest
event - and re-adding the id after a dismissal re-queues it.
*/

$msgId = '0.26.0/platform-change-detected';

$event = Option::getOption('webp-express-platform-change-event', false);
if (!is_array($event) || !isset($event['changes']) || !is_array($event['changes'])) {
    // nothing to report after all - remove the message so it is not run again
    DismissableGlobalMessages::dismissMessage($msgId);
    return;
}

$changeList = '';
foreach ($event['changes'] as $change) {
    $changeList .= '- ' . $change . '<br>';
}

if (isset($event['recovered']) && $event['recovered']) {
    $extra = '';
    if (!empty($event['structure-flipped'])) {
        $extra .= ' The destination structure was changed to <i>Image roots</i>, as the document root could no longer be used for structuring the webp files.';
    }
    if (isset($event['moved']) && ($event['moved'] > 0)) {
        $extra .= ' ' . $event['moved'] . ' converted images were moved to the new folder structure.';
    }
    DismissableGlobalMessages::printDismissableMessage(
        'success',
        'WebP Express detected that the platform configuration had changed since the settings were saved:<br>' .
            $changeList .
            'The configuration and the .htaccess rules were regenerated automatically, so everything is back in sync.' .
            $extra,
        $msgId,
        [
            ['text' => 'Ok'],
        ]
    );
} else {
    DismissableGlobalMessages::printDismissableMessage(
        'warning',
        'WebP Express detected that the platform configuration has changed since the settings were saved:<br>' .
            $changeList .
            'The configuration could <b>not</b> be regenerated automatically (this usually means a file permission problem). ' .
            'Please click the button, then use <i>Save settings and force new .htaccess rules</i> to bring everything back in sync.',
        $msgId,
        [
            ['text' => 'Open the WebP Express settings', 'redirect-to-settings' => true],
        ]
    );
}
