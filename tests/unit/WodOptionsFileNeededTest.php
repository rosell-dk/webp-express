<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\Config;

/**
 * When is the generated wod-options file needed at all (todo 014
 * follow-up)? Only the standalone converter scripts read it (redirection
 * to converter / create-webp-upon-request), and it contains converter
 * API keys - so when neither redirection is enabled, it is only written
 * (or kept) if we cannot positively prove that the .htaccess serving
 * stack is the one handling requests:
 *
 * - either redirection option enabled -> always needed
 * - server not positively Apache/LiteSpeed -> needed (nginx installs use
 *   hand-written rules the plugin cannot see; dual Apache-PHP /
 *   nginx-images setups cannot be identified from the save request)
 * - capability probes not both positively true -> needed (fail-safe)
 *
 * The probes are the stored HTTP loopback results: modRewriteWorking
 * (mod_rewrite in .htaccess works) and passThroughEnvWorking (a rewrite
 * to a script with an env var reaches PHP) - both can only pass when the
 * serving stack actually processes our .htaccess rules.
 */
class WodOptionsFileNeededTest extends TestCase
{
    private function configWithProbes($probes, $converter = false, $realizer = false)
    {
        return [
            'enable-redirection-to-converter' => $converter,
            'enable-redirection-to-webp-realizer' => $realizer,
            'base-htaccess-on-these-capability-tests' => $probes,
        ];
    }

    private function provenProbes()
    {
        return [
            'modRewriteWorking' => true,
            'passThroughEnvWorking' => true,
        ];
    }

    public function testNeededWhenRedirectionToConverterIsEnabled()
    {
        $config = $this->configWithProbes($this->provenProbes(), true, false);
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));
    }

    public function testNeededWhenRedirectionToWebpRealizerIsEnabled()
    {
        $config = $this->configWithProbes($this->provenProbes(), false, true);
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));
    }

    public function testNotNeededWhenBothRedirectionsOffAndHtaccessStackProven()
    {
        $config = $this->configWithProbes($this->provenProbes(), false, false);
        $this->assertFalse(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));
        $this->assertFalse(Config::isWodOptionsFileNeeded($config, 'LiteSpeed'));
    }

    public function testNeededWhenServerSoftwareIsNginxEvenWithProbes()
    {
        // Hand-written nginx rules point at the wod scripts and are
        // invisible to the plugin - the file must stay.
        $config = $this->configWithProbes($this->provenProbes(), false, false);
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, 'nginx/1.25'));
    }

    public function testNeededWhenServerSoftwareIsIndeterminate()
    {
        // PHP-FPM behind a proxy does not reliably report the front
        // server - indeterminate means keep the file (fail-safe).
        $config = $this->configWithProbes($this->provenProbes(), false, false);
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, ''));
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, null));
    }

    public function testNeededWhenProbesAreMissing()
    {
        // capability array present but without the rewrite probes
        // (configs stored before modRewriteWorking was saved)
        $config = $this->configWithProbes(['passThroughHeaderWorking' => false]);
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));

        // no capability results at all
        $config = ['enable-redirection-to-converter' => false, 'enable-redirection-to-webp-realizer' => false];
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));
    }

    public function testNeededWhenRewriteProbeDidNotPass()
    {
        $probes = $this->provenProbes();
        $probes['modRewriteWorking'] = false;
        $config = $this->configWithProbes($probes);
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));

        // null (inconclusive - loopback request failed) must also keep it
        $probes['modRewriteWorking'] = null;
        $config = $this->configWithProbes($probes);
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));
    }

    public function testNeededWhenEnvPassthroughProbeDidNotPass()
    {
        $probes = $this->provenProbes();
        $probes['passThroughEnvWorking'] = false;
        $config = $this->configWithProbes($probes);
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));

        $probes['passThroughEnvWorking'] = null;
        $config = $this->configWithProbes($probes);
        $this->assertTrue(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));
    }

    public function testNotNeededWithMissingFlagKeysWhenStackIsProven()
    {
        $config = ['base-htaccess-on-these-capability-tests' => $this->provenProbes()];
        $this->assertFalse(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));
    }
}
