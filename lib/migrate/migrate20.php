<?php

namespace WebPExpress;

use \WebPExpress\Option;

function webpexpress_migrate20() {

    // Update migrate version right away to minimize risk of running the update twice in a multithreaded environment
    Option::updateOption('webp-express-migration-version', '20');

    // Phase 6 (#663): the image-roots .htaccess rules changed shape - the
    // source capture is now anchored on %{REQUEST_URI} with the image
    // root's URL prefix, and the cache/dummy existence checks have a
    // %{DOCUMENT_ROOT}-token arm OR-ed with the absolute spelling. Existing
    // installs keep working with the old rules, but they would not gain
    // the move resilience until the next save or drift regeneration - so
    // regenerate once, deferred to a cron event like in migrate14-19
    // (regeneration runs capability self-tests, which do not belong in the
    // admin_init request that runs this migration).
    wp_schedule_single_event(time() + 1, 'webp_express_task_regenerate_config_and_htaccess');
}

webpexpress_migrate20();
