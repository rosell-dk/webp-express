<?php
/**
 * Configure WebP Express for the multisite scenario and place test images.
 *
 * Run by setup.sh via:
 *   wp eval-file docker/multisite-shared/configure.php
 *
 * Scenario parameters come from the scenario compose file (cli service env):
 *   MS_TYPE (subdir|subdomain), MS_ACTIVATE (network|persite), MS_STRUCTURE (imageroots|docroot)
 *
 * The settings are saved through the plugin's own save path
 * (RuntimeConfigGenerator::saveConfigurationAndHTAccess with forced rules), so the config
 * files, the wod options and the .htaccess files are generated exactly like
 * a real settings save - in network mode from the main site's context
 * (the network admin), in per-site mode from each site's own context
 * (which is the whole point of the scenario: the image-roots definition
 * then picks up that site's uploads dir, uploads/sites/<id>).
 */

use WebPExpress\Config;
use WebPExpress\Paths;
use WebPExpress\RuntimeConfigGenerator;

$msActivate = getenv('MS_ACTIVATE');
$msStructure = getenv('MS_STRUCTURE');
$structure = ($msStructure === 'docroot') ? 'doc-root' : 'image-roots';

$pluginDir = dirname(dirname(__DIR__));   // docker/multisite-shared -> plugin root
$fixture = $pluginDir . '/test/very-small.jpg';

if (!file_exists($fixture)) {
    WP_CLI::error('fixture not found: ' . $fixture);
}

// Like the options page does before a save (page-messages.php): make sure
// the dirs exist. Since #664 saveRules() creates missing target dirs
// (uploads, cache) itself, the cache creation here is belt-and-braces;
// the content dir is still needed first because the config dir creation
// is not recursive.
if (!Paths::createContentDirIfMissing()) {
    WP_CLI::error('could not create the webp-express content dir');
}
if (!Paths::createCacheDirIfMissing()) {
    WP_CLI::error('could not create the cache dir');
}

/**
 * Build the scenario config (same options in all eight scenarios - only the
 * destination structure differs).
 */
function weMsBuildConfig($structure)
{
    $config = Config::loadConfigAndFix();
    $config['operation-mode'] = 'varied-image-responses';
    $config['destination-folder'] = 'separate';
    $config['destination-extension'] = 'append';
    $config['destination-structure'] = $structure;
    $config['image-types'] = 3;               // jpeg + png
    $config['scope'] = ['uploads'];
    $config['redirect-to-existing-in-htaccess'] = true;
    $config['enable-redirection-to-converter'] = true;
    $config['enable-redirection-to-webp-realizer'] = true;
    $config['prevent-using-webps-larger-than-original'] = false;
    $config['cache-control'] = 'no-header';
    return $config;
}

/**
 * Place the test image of one blog (same name in every blog - that is the
 * collision probe) and convert it in that blog's own context - exactly what
 * the upload hook does.
 */
function weMsPlaceAndConvert($blogId, $fixture)
{
    switch_to_blog($blogId);
    $uploadDir = wp_upload_dir(null, false);
    $dir = $uploadDir['basedir'] . '/2026/12';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $source = $dir . '/shared-name.jpg';
    copy($fixture, $source);

    $result = \WebPExpress\Convert::convertFile($source);
    restore_current_blog();
    return [$source, $result];
}

if ($msActivate === 'persite') {
    // each site saves its own settings, from its own context
    foreach ([1, 2, 3] as $blogId) {
        switch_to_blog($blogId);
        $config = weMsBuildConfig($structure);
        $result = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config, true);
        restore_current_blog();
        WP_CLI::log('site ' . $blogId . ': ' . ($result->isFullSuccess() ? 'config + rules saved' : 'FAILED saving config'));
    }
} else {
    // network mode: one config, saved from the main site's context (like the network admin)
    switch_to_blog(1);
    $config = weMsBuildConfig($structure);
    $result = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config, true);
    restore_current_blog();
    WP_CLI::log($result->isFullSuccess() ? 'config + rules saved (network)' : 'FAILED saving config');
}

// test images: the same-named file in every blog (the collision probe),
// converted in each blog's own context (what the upload hook does)
foreach ([1, 2, 3] as $blogId) {
    list($source, $result) = weMsPlaceAndConvert($blogId, $fixture);
    WP_CLI::log('site ' . $blogId . ': ' . basename($source) . ' - ' .
        (empty($result['success']) ? 'conversion FAILED (' . $result['msg'] . ')' : 'converted'));
}

WP_CLI::success('scenario configured');
