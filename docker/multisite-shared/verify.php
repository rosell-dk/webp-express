<?php
/**
 * Verify a multisite scenario against the destination conventions (#612).
 *
 * Run from a scenario folder:
 *   docker compose run --rm cli wp eval-file docker/multisite-shared/verify.php
 *
 * Exits non-zero when any check fails. The expectations are the DESIRED
 * conventions (hardcoded here on purpose - an oracle independent of the
 * plugin's own path calculations):
 *
 *   1. A sub-site image converted in the sub-site's own context (what the
 *      upload hook does) lands at
 *      webp-images/uploads/sites/<id>/<rel>        (image-roots structure)
 *      webp-images/doc-root/wp-content/uploads/sites/<id>/<rel>   (doc-root)
 *      - and NOT at the un-sited path webp-images/uploads/<rel>
 *   2. The deletion hook removes the delivered webp.
 *   3. A request for a converted image is served directly by the .htaccess
 *      rules (the X-WebP-Express header says so) - not through PHP.
 *   4. Two sub-sites with the same-named upload get distinct webps
 *      (no cross-site intertwining).
 *
 * Before the phase 4 fix, checks 1-4 fail in the image-roots scenarios and
 * pass in the doc-root scenarios - that is the point: they reproduce the
 * consequence cases from the #612 analysis. The fix turns them green.
 *
 * Note: wp eval-file includes this file in a function scope, so the check
 * tally lives in static properties (globals would not survive).
 *
 * The HTTP assertions talk to the wordpress service directly (raw socket,
 * see weMsFetchUrl) - the cli container is not a web server.
 */

use WebPExpress\Convert;
use WebPExpress\HandleDeleteFileHook;

class WeMsVerifyState
{
    public static $checks = 0;
    public static $failures = [];
}

function weMsCheck($label, $ok)
{
    WeMsVerifyState::$checks++;
    if ($ok) {
        WP_CLI::log('  ok   ' . $label);
    } else {
        WeMsVerifyState::$failures[] = $label;
        WP_CLI::log('  FAIL ' . $label);
    }
}

$msStructure = getenv('MS_STRUCTURE');
$cacheRoot = WP_CONTENT_DIR . '/webp-express/webp-images';
if ($msStructure === 'docroot') {
    // expected cache path per sub-site image: <cache>/doc-root/wp-content/uploads/sites/<id>/<rel>
    $expectedDirForSubSite = function ($blogId) use ($cacheRoot) {
        return $cacheRoot . '/doc-root/wp-content/uploads/sites/' . $blogId;
    };
} else {
    $expectedDirForSubSite = function ($blogId) use ($cacheRoot) {
        return $cacheRoot . '/uploads/sites/' . $blogId;
    };
}
$unsitedDir = $cacheRoot . '/uploads';   // the path that must never hold sub-site files

$pluginDir = dirname(dirname(__DIR__));
$fixture = $pluginDir . '/test/very-small.jpg';

// unique filenames per run, so re-running verify is deterministic
$run = substr(uniqid(), -6);

/**
 * Place a fresh image in a blog's uploads and convert it in that blog's
 * context (what the upload hook does).
 *
 * The HTTP URL is built from wp_upload_dir()['baseurl'] - WordPress's own
 * source of truth. In subdirectory multisite that is the shared wp-content
 * (http://example.test/wp-content/uploads/sites/2/...), NOT the site's own
 * URL prefix (http://example.test/site2/...).
 *
 * @return array [source, expectedCachePath, httpUrl, result]
 */
function weMsConvertFresh($blogId, $name, $fixture, $expectedDirForSubSite)
{
    switch_to_blog($blogId);
    $uploadDir = wp_upload_dir(null, false);
    $dir = $uploadDir['basedir'] . '/2026/12';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $source = $dir . '/' . $name;
    copy($fixture, $source);
    $result = Convert::convertFile($source);
    $expected = $expectedDirForSubSite($blogId) . '/2026/12/' . $name . '.webp';
    $httpUrl = $uploadDir['baseurl'] . '/2026/12/' . $name;
    restore_current_blog();
    return [$source, $expected, $httpUrl, $result];
}

/**
 * Raw HTTP request against the wordpress service (docker DNS resolves the
 * service name from the cli container), sending the site's own Host header -
 * the site URL contains the host-mapped port (http://localhost:<port>),
 * which does not exist inside the docker network. This is exactly what a
 * browser receives: real Apache delivery, no WP HTTP layer in between.
 *
 * @return array  [responseCode, headersArray] - headersArray is assoc,
 *                keys lower-cased. On connection failure: [0, []]
 */
function weMsFetchUrl($url)
{
    $parts = parse_url($url);
    $host = $parts['host'];
    $hostHeader = isset($parts['port']) ? ($host . ':' . $parts['port']) : $host;
    $path = (isset($parts['path']) ? $parts['path'] : '/') . (isset($parts['query']) ? ('?' . $parts['query']) : '');

    $fp = @fsockopen('wordpress', 80, $errno, $errstr, 10);
    if ($fp === false) {
        WP_CLI::log('  request error: cannot connect to the wordpress service (' . $errstr . ')');
        return [0, []];
    }
    fwrite($fp, 'GET ' . $path . " HTTP/1.1\r\n" .
        'Host: ' . $hostHeader . "\r\n" .
        "Accept: image/webp,image/*,*/*;q=0.8\r\n" .
        "Connection: close\r\n\r\n");
    $raw = '';
    while (!feof($fp)) {
        $raw .= fread($fp, 4096);
    }
    fclose($fp);

    $headerBlock = substr($raw, 0, strpos($raw, "\r\n\r\n"));
    $lines = explode("\r\n", $headerBlock);
    $code = intval(preg_replace('#^HTTP/[\d.]+\s+(\d+).*$#', '$1', array_shift($lines)));
    $headers = [];
    foreach ($lines as $line) {
        $pos = strpos($line, ':');
        if ($pos !== false) {
            $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }
    }
    return [$code, $headers];
}

WP_CLI::log('== 1. conversion location (the upload-hook context) ==');
list($src2, $expected2, $httpUrl2, $result2) = weMsConvertFresh(2, 'verify-' . $run . '.jpg', $fixture, $expectedDirForSubSite);
weMsCheck('conversion succeeded', !empty($result2['success']));
weMsCheck('webp at the sited path (' . $expectedDirForSubSite(2) . ')', file_exists($expected2));
weMsCheck('no un-sited duplicate at ' . $unsitedDir, !file_exists($unsitedDir . '/2026/12/verify-' . $run . '.jpg.webp'));

WP_CLI::log('== 2. deletion hook ==');
// ensure the delivered webp exists (convert +, if needed, one HTTP request),
// then delete the source through the hook and check that the webp is gone.
weMsFetchUrl($httpUrl2);
weMsCheck('delivered webp exists after request', file_exists($expected2));
switch_to_blog(2);
HandleDeleteFileHook::deleteAssociatedWebP($src2);
restore_current_blog();
weMsCheck('deletion hook removed the delivered webp', !file_exists($expected2));

WP_CLI::log('== 3. direct delivery (served by the rules, not PHP) ==');
// fresh image, converted the way the upload hook converts, then requested -
// the very first request must be served directly by the .htaccess rules.
list($src3, $expected3, $httpUrl3, $result3) = weMsConvertFresh(2, 'direct-' . $run . '.jpg', $fixture, $expectedDirForSubSite);
list($code3, $headers3) = weMsFetchUrl($httpUrl3);
weMsCheck('request answered 200', ($code3 == 200));
weMsCheck('served as image/webp', (strpos($headers3['content-type'] ?? '', 'image/webp') !== false));
weMsCheck(
    'served directly by the rules (X-WebP-Express: "Redirected directly to existing webp")',
    (isset($headers3['x-webp-express']) && (strpos($headers3['x-webp-express'], 'Redirected directly') !== false))
);

WP_CLI::log('== 4. no cross-site intertwining ==');
list($srcA, $expectedA, $httpUrlA, $resA) = weMsConvertFresh(2, 'collide-' . $run . '.jpg', $fixture, $expectedDirForSubSite);
list($srcB, $expectedB, $httpUrlB, $resB) = weMsConvertFresh(3, 'collide-' . $run . '.jpg', $fixture, $expectedDirForSubSite);
weMsCheck('site 2 webp exists', file_exists($expectedA));
weMsCheck('site 3 webp exists', file_exists($expectedB));
weMsCheck('site 2 and site 3 webps are distinct files', ($expectedA != $expectedB));

WP_CLI::log('');
if (count(WeMsVerifyState::$failures) > 0) {
    WP_CLI::error(count(WeMsVerifyState::$failures) . ' of ' . WeMsVerifyState::$checks . ' checks failed');
} else {
    WP_CLI::success('all ' . WeMsVerifyState::$checks . ' checks passed');
}
