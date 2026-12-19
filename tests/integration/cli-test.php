<?php

/**
 * Integration test for the WP CLI commands.
 *
 * Runs the real `wp webp-express` commands against the Apache dev environment
 * in docker/apache-php83-dev. Requires Docker Desktop and a WordPress
 * installation (see docker/README.md).
 *
 * Note: the flush test deletes the generated webp files of that dev
 * installation. They are regenerated on demand, but do not point this at an
 * environment you care about.
 *
 * Usage: php tests/integration/cli-test.php
 */

$repoRoot = dirname(__DIR__, 2);
$dockerDir = $repoRoot . '/docker/apache-php83-dev';

$tests = 0;
$failures = 0;

/**
 * Run a command and return [exit code, combined stdout+stderr].
 */
function runCommand($command, $workingDir)
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $workingDir);
    if (!is_resource($process)) {
        return [null, 'Could not start command: ' . $command];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout . $stderr];
}

/**
 * Run a `wp` command in the dev environment.
 */
function wp($args, $dockerDir)
{
    return runCommand('docker compose run --rm cli wp ' . $args, $dockerDir);
}

function check($label, $condition, $output = '')
{
    global $tests, $failures;
    $tests++;
    if ($condition) {
        echo "PASS  $label\n";
        return;
    }
    $failures++;
    echo "FAIL  $label\n";
    if ($output !== '') {
        foreach (explode("\n", trim($output)) as $line) {
            echo '      ' . $line . "\n";
        }
    }
}

// --- Preconditions -----------------------------------------------------------

list($exitCode, $output) = runCommand('docker info', $repoRoot);
if ($exitCode !== 0) {
    fwrite(STDERR, "Docker is not available. Is Docker Desktop running?\n" . $output . "\n");
    exit(2);
}

list($exitCode, $output) = runCommand('docker compose ps --status running --services', $dockerDir);
$runningServices = preg_split('/\R/', trim($output));
foreach (['db', 'wordpress'] as $service) {
    if (!in_array($service, $runningServices, true)) {
        fwrite(
            STDERR,
            "The Apache dev environment is not running.\n" .
            "Start it first:\n" .
            "  cd docker/apache-php83-dev\n" .
            "  docker compose up -d\n"
        );
        exit(2);
    }
}

list($exitCode, $output) = wp('core is-installed', $dockerDir);
if ($exitCode !== 0) {
    fwrite(
        STDERR,
        "WordPress is not installed in the dev environment.\n" .
        "Open http://localhost:8080 and complete the installation first.\n"
    );
    exit(2);
}

// --- Tests -------------------------------------------------------------------

list($exitCode, $output) = wp('help webp-express', $dockerDir);
check(
    'the webp-express command is registered with its subcommands',
    $exitCode === 0 && strpos($output, 'convert') !== false && strpos($output, 'flushwebp') !== false,
    $output
);

list($exitCode, $output) = wp('webp-express convert --help', $dockerDir);
check(
    'convert --help documents --auto-limit-headroom',
    $exitCode === 0 && strpos($output, '--auto-limit-headroom') !== false,
    $output
);

list($exitCode, $output) = wp('webp-express convert', $dockerDir);
check(
    'convert runs and logs the conversion settings',
    $exitCode === 0 && strpos($output, 'Auto-limit headroom:') !== false,
    $output
);

list($exitCode, $output) = wp('webp-express convert --auto-limit-headroom=50', $dockerDir);
check(
    'convert accepts --auto-limit-headroom',
    $exitCode === 0 && strpos($output, 'Auto-limit headroom: 50') !== false,
    $output
);

list($exitCode, $output) = wp('webp-express convert --auto-limit-headroom=101', $dockerDir);
check(
    'convert rejects an out-of-range --auto-limit-headroom',
    $exitCode !== 0 && strpos($output, 'auto-limit-headroom must be a number between 0 and 100') !== false,
    $output
);

// Conversion smoke test in a throwaway folder inside uploads. The fixture is
// copied there so nothing is written into the plugin checkout (which is bind
// mounted from the repository).
$tempUploadDir = '/var/www/html/wp-content/uploads/webp-express-cli-test';
$tempUploadDirRel = 'uploads/webp-express-cli-test';
runCommand(
    'docker compose run --rm cli sh -c "rm -rf ' . $tempUploadDir . ' && mkdir -p ' . $tempUploadDir .
    ' && cp /var/www/html/wp-content/plugins/webp-express/test/small-q61.jpg ' . $tempUploadDir . '/"',
    $dockerDir
);

list($exitCode, $output) = wp('webp-express convert ' . $tempUploadDirRel . ' --quality=50 --reconvert', $dockerDir);
check(
    'convert <location> converts an image',
    $exitCode === 0 && strpos($output, 'OK.') !== false,
    $output
);

list($exitCode, $output) = wp('webp-express flushwebp', $dockerDir);
check(
    'flushwebp runs and reports the result',
    $exitCode === 0 && strpos($output, 'Flushed') !== false,
    $output
);

runCommand('docker compose run --rm cli rm -rf ' . $tempUploadDir, $dockerDir);

// --- Summary -----------------------------------------------------------------

echo "\n{$tests} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
