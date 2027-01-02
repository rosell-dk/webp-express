<?php

namespace WebPExpress;

require_once __DIR__ . '/../../migrate/MigrationRegenerator.php';

$msgId = MigrationRegenerator::FAILED_MESSAGE_ID;

$pending = MigrationRegenerator::getPendingRegeneration();
if ($pending === false || empty($pending['failed'])) {
    // Healed (or never failed): dismiss, so this is not run again
    // until the next failure queues it afresh (#683)
    DismissableGlobalMessages::dismissMessage($msgId);
    return;
}

DismissableGlobalMessages::printDismissableMessage(
    'error',
    'WebP Express has been unable to regenerate its configuration and .htaccess rules since the last update, ' .
        'despite several attempts. The rules your site is serving may therefore be outdated. ' .
        'Please <a href="' . Paths::getSettingsUrl() . '">re-save the WebP Express settings</a>, ' .
        'which regenerates them. If the problem persists, check that the wp-content/webp-express folder ' .
        'is writable, then try again.',
    $msgId,
    [
        ['text' => 'Go to settings', 'redirect-to-settings' => true],
        ['text' => 'Dismiss'],
    ]
);
