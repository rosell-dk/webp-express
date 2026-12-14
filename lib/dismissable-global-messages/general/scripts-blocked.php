<?php

namespace WebPExpress;

$msgId = 'general/scripts-blocked';

$blockedByKadence = ScriptsBlockedHealthCheck::isBlockedByKadenceSecurity();

if ($blockedByKadence) {
    $msg = '<p><b>WebP Express:</b> Kadence Security (formerly iThemes/Solid Security) has <b>"Disable PHP in Plugins"</b> enabled. ' .
        'This blocks direct requests to PHP files inside the plugins folder, so WebP Express\'s "redirection to converter" (<code>webp-on-demand.php</code>) <b>will not work</b> while redirection is enabled. ' .
        'Images may fail to be converted/served as WebP (for example thumbnails in the Media Library).</p>' .
        '<p><b>How to fix it:</b> In Kadence Security, go to <i>Security &gt; Settings &gt; Advanced &gt; System Tweaks &gt; PHP Execution</i> and turn off <b>"Disable PHP in Plugins"</b>. ' .
        'Then re-save WebP Express settings.</p>' .
        '<p>Alternatively, turn off "Enable redirection to converter" / "Create webp files upon request?" in WebP Express and rely on "Convert on upload" and "Bulk Convert" instead (these do not need direct PHP access).</p>';
} else {
    $msg = '<p><b>WebP Express:</b> Direct access to the plugin\'s PHP scripts is blocked on this site. ' .
        'This breaks "redirection to converter" (webp-on-demand.php) and the .htaccess capability tests, so images may fail to be converted/served as WebP (for example thumbnails in the Media Library).</p>' .
        '<p>This is commonly caused by a security plugin or a server rule that blocks direct execution of PHP files inside the plugins folder (for example the "Disable PHP in Plugins" option in Kadence/iThemes/Solid Security).</p>' .
        '<p><b>How to fix it:</b> Allow direct PHP execution for this plugin (and then re-save WebP Express settings), ' .
        'or turn off "Enable redirection to converter" / "Create webp files upon request?" and rely on "Convert on upload" and "Bulk Convert" instead.</p>';
}

DismissableGlobalMessages::printDismissableMessage(
    'warning',
    $msg,
    $msgId,
    [
        ['text' => 'Dismiss']
    ]
);
