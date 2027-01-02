<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\GenerationResult;

/**
 * The explicit outcome contract of a full generated-files generation
 * (#698). Later stages are false when an earlier stage failed; the
 * result reports the first stage that did not succeed and only counts
 * the whole generation as successful when every stage succeeded.
 */
class GenerationResultTest extends TestCase
{
    private function successfulResult()
    {
        $result = new GenerationResult();
        $result->configSaved = true;
        $result->wodOptionsSaved = true;
        $result->rewriteRulesNeededUpdate = true;
        $result->rulesSaved = true;
        $result->foundationStamped = true;
        $result->rulesResult = [true, ['uploads'], [], [], []];
        return $result;
    }

    public function testDefaultResultIsNotSuccessfulAndFailsAtConfig()
    {
        $result = new GenerationResult();

        $this->assertFalse($result->configSaved);
        $this->assertFalse($result->wodOptionsSaved);
        $this->assertFalse($result->rewriteRulesNeededUpdate);
        $this->assertFalse($result->rulesSaved);
        $this->assertFalse($result->foundationStamped);
        $this->assertNull($result->rulesResult);
        $this->assertFalse($result->isFullSuccess());
        $this->assertSame('config', $result->failedStage());
    }

    public function testFullSuccessRequiresEveryGenerationStage()
    {
        $result = $this->successfulResult();

        $this->assertTrue($result->isFullSuccess());
        $this->assertNull($result->failedStage());
    }

    public function testWodOptionsFailureIsReportedBeforeRules()
    {
        $result = $this->successfulResult();
        $result->wodOptionsSaved = false;
        $result->rulesSaved = false;
        $result->foundationStamped = false;
        $result->rulesResult = null;

        $this->assertFalse($result->isFullSuccess());
        $this->assertSame('wod-options', $result->failedStage());
    }

    public function testRulesFailureIsReportedSeparatelyFromConfigAndWod()
    {
        $result = $this->successfulResult();
        $result->rulesSaved = false;
        $result->foundationStamped = false;

        $this->assertTrue($result->configSaved);
        $this->assertTrue($result->wodOptionsSaved);
        $this->assertFalse($result->isFullSuccess());
        $this->assertSame('rules', $result->failedStage());
    }

    public function testFoundationStampFailureIsSeparateFromFileOutcomes()
    {
        $result = $this->successfulResult();
        $result->foundationStamped = false;

        $this->assertTrue($result->configSaved);
        $this->assertTrue($result->wodOptionsSaved);
        $this->assertTrue($result->rulesSaved);
        $this->assertFalse($result->isFullSuccess());
        $this->assertSame('foundation', $result->failedStage());
    }

    public function testRulesNeededUpdateFlagDoesNotAffectSuccess()
    {
        $result = $this->successfulResult();
        $result->rewriteRulesNeededUpdate = false;

        $this->assertTrue($result->isFullSuccess());
        $this->assertNull($result->failedStage());
    }

    public function testRulesSavedIsAuthoritativeEvenWithoutRulesDetail()
    {
        // The raw HTAccess::saveRules() tuple is detail for messages; the
        // success decision comes from the explicit rulesSaved field.
        $result = $this->successfulResult();
        $result->rulesResult = null;

        $this->assertTrue($result->isFullSuccess());
    }
}
