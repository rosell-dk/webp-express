<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;

/**
 * Guards the executable bit of the bundled cwebp binaries in git (issue #641).
 *
 * Both publishing channels depend on the git file mode: GitHub release zips
 * are generated from git and honor 100755, and scripts/sync-to-svn.ps1 maps
 * git modes to svn:executable for the WordPress.org SVN trunk.
 *
 * The bit is easily lost: Composer extracts dist zips without restoring unix
 * permissions, and Windows checkouts have no exec bit at all, so a vendor
 * update done on Windows commits the binaries as 100644. The filesystem
 * cannot be checked here (the suite may run on Windows); the git index is
 * the authority.
 *
 * Fix a violation with:
 *   git update-index --chmod=+x <file>
 *
 * @coversNothing
 */
class BundledBinariesExecutableTest extends TestCase
{
    public function testBundledBinariesAreExecutableInGit()
    {
        $baseDir = str_replace('\\', '/', dirname(__DIR__, 2));
        $binDir = 'vendor/rosell-dk/webp-convert/src/Convert/Converters/Binaries';

        $this->assertDirectoryExists($baseDir . '/' . $binDir, 'Bundled binaries directory is missing');

        $output = [];
        $exitCode = 0;
        exec('git -C ' . escapeshellarg($baseDir) . ' ls-files -s -- ' . escapeshellarg($binDir) . ' 2>&1', $output, $exitCode);
        if ($exitCode !== 0) {
            $this->markTestSkipped('git not available: ' . implode("\n", $output));
        }

        $this->assertNotEmpty($output, 'No bundled binaries found in git');

        $violations = [];
        foreach ($output as $line) {
            if (preg_match('/^(\d{6}) \w+ \d+\t(.+)$/', $line, $matches)) {
                if ($matches[1] !== '100755') {
                    $violations[] = $matches[2] . ' (mode ' . $matches[1] . ')';
                }
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Bundled binaries must be 100755 in git (issue #641). Fix with:\n" .
            "git update-index --chmod=+x <file>\nFound:\n" . implode("\n", $violations)
        );
    }
}
