<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\HTAccess;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\Paths;

/**
 * 0.15.0: introduces the "scope" option, seeded from where the
 * rules currently live (and can be written).
 */
class Migrate11 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (!is_array($ctx->config)) {
            return;
        }

        $rootsWithRulesIn = HTAccess::getRootsWithWebPExpressRulesIn();

        if (in_array('index', $rootsWithRulesIn)) {
            $scope = ['index', 'plugins', 'themes', 'uploads', 'wp-content'];
        } elseif (in_array('wp-content', $rootsWithRulesIn)) {
            $scope = ['plugins', 'themes', 'uploads', 'wp-content'];
        } else {
            $scope = ['themes', 'uploads'];
        }

        // However, if some of the roots cannot be used, we remove these.
        $scope2 = [];
        foreach ($scope as $rootId) {
            if (Paths::canWriteHTAccessRulesInDir($rootId)) {
                $scope2[] = $rootId;
            }
        }
        if (count($scope2) == 0) {
            $ctx->addMessage(
                'warning',
                'WebP Express cannot update the .htaccess rules that it needs to. ' .
                    'Please go to WebP Express settings and click "Save settings and force new .htaccess rules".'
            );
            $scope2 = ['themes', 'uploads'];
        }

        $ctx->config['scope'] = $scope2;

        $ctx->requestWodOptionsRegeneration();
        $ctx->requestHtaccessRegeneration();
    }
}
