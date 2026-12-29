<?php

namespace WebPExpress;

use \WebPExpress\Migrations\GdLosslessNotice;

require_once __DIR__ . '/../../migrate/GdLosslessNotice.php';

$msgId = GdLosslessNotice::MESSAGE_ID;

$config = Config::loadConfigAndFix(false);
$variant = GdLosslessNotice::getNoticeVariant($config);

switch ($variant) {
    case 'pngs-disabled-gd-only':
        $msg = '<p><b>Gd can now encode PNGs losslessly!</b></p>' .
            '<p>You are currently only converting JPEGs. If you turned PNG conversion off because ' .
            'Gd could not preserve PNG quality, it may be worth turning it back on. With encoding ' .
            'set to Auto, WebP Express tries lossless too and keeps the smaller file.</p>';
        break;

    case 'pngs-disabled-others':
        $otherLosslessIds = GdLosslessNotice::getOtherLosslessCapableConverterIds($config);
        $msg = '<p><b>Gd can now encode PNGs losslessly!</b></p>' .
            '<p>You are currently only converting JPEGs, but your converter stack can encode PNGs ' .
            'losslessly with ' . implode(', ', $otherLosslessIds) . ' - and Gd can now do it as well. ' .
            'If you disabled PNGs earlier because no available converter supported lossless, ' .
            'this may be a good time to reconsider.</p>';
        break;

    case 'gd-first':
        $msg = '<p><b>Gd can now encode PNGs losslessly</b></p>' .
            '<p>Up until now, the Gd conversion method could only produce lossy webps. If asked to produce lossless, it fell' .
            'back to lossy. Lossy is actually quite good, also for PNGs, but for some images, lossless would produce a smaller file in pretty good quality (although not lossless). ' .
            'As Gd is currently the first operational converter on your system, chances are that many (if not all) of the converted images ' .
            'are lossy due to lossless conversion not being available. If you feel that its worth it, feel free to reconvert (use the "Delete converted files" ' . 
            'and then the Bulk Convert button on the options page). PS: Clicking Delete converted files will provide you with the option only to delete the PNG conversions.' . 
            '</p>';
        break;

    default:
        // Conditions no longer apply (e.g. settings changed before the
        // notice was rendered): dismiss so it is not checked on every
        // admin request.
        DismissableGlobalMessages::dismissMessage($msgId);
        return;
}

DismissableGlobalMessages::printDismissableMessage(
    'info',
    $msg,
    $msgId,
    [
        ['text' => 'Take me to the WebP Express settings', 'redirect-to-settings' => true],
        ['text' => 'Dismiss'],
    ]
);
