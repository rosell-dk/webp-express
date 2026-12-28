<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use WebPExpress\ConvertHelperIndependent;
use WebPExpress\ImageRoots;
use WebPExpress\SanityException;
use WebPExpress\WebPRealizer;

/**
 * Phase 1 of the path plan (#656): the conversion pipeline anchors its sanity
 * checks at the image roots / cache root instead of the document root.
 *
 * The fixtures simulate the hosts behind the "Paths, image roots and sanity
 * checks" reports (#344, #584, #614): the document root exists but the
 * WordPress installation - and with it the image roots - lives elsewhere.
 *
 * The conversion is driven with a converter id that does not exist, so the
 * run provably gets past the sanity checks (the "ConverterNotFound" message)
 * without depending on any conversion method being available.
 */
class ConvertRootsAnchoringTest extends TestCase
{
    private $base;
    private $docRoot;
    private $uploadsRoot;
    private $contentDir;
    private $cacheRoot;
    private $logDir;
    private $previousDocumentRoot;
    private $previousErrorLog;
    private $logFile;

    protected function setUp(): void
    {
        $this->previousErrorLog = ini_set('error_log', tempnam(sys_get_temp_dir(), 'we-roots-log-'));

        $base = str_replace('\\', '/', sys_get_temp_dir()) . '/we-roots-' . uniqid();
        $this->base = $base;
        $this->docRoot = $base . '/site';
        $this->uploadsRoot = $base . '/elsewhere/wp-content/uploads';
        $this->contentDir = $base . '/elsewhere/wp-content/webp-express';
        $this->cacheRoot = $this->contentDir . '/webp-images';
        $this->logDir = $this->contentDir . '/log';

        // A host that has set the document root up "wrongly": the WordPress
        // installation (and every image root) is outside it.
        mkdir($this->docRoot, 0777, true);
        mkdir($this->uploadsRoot, 0777, true);
        mkdir($this->cacheRoot, 0777, true);
        mkdir($base . '/outside', 0777, true);
        file_put_contents($this->uploadsRoot . '/img.jpg', 'x');

        $this->previousDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : null;
        $_SERVER['DOCUMENT_ROOT'] = $this->docRoot;
    }

    protected function tearDown(): void
    {
        if ($this->previousDocumentRoot === null) {
            unset($_SERVER['DOCUMENT_ROOT']);
        } else {
            $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        }
        unset($_GET['xdestination'], $_GET['destination']);

        $this->removeDir($this->base);
        if ($this->previousErrorLog !== false) {
            ini_set('error_log', $this->previousErrorLog);
        }
        if ($this->logFile !== null) {
            @unlink($this->logFile);
        }
    }

    private function removeDir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }

    private function imageRoots()
    {
        return new ImageRoots([
            ['id' => 'uploads', 'url' => 'http://example.com/wp-content/uploads', 'abs-path' => $this->uploadsRoot],
            // the "index" root sits at the document root, like on a standard install
            ['id' => 'index', 'url' => 'http://example.com', 'abs-path' => $this->docRoot],
        ]);
    }

    /**
     * The roots array the WP-side callers pass down (#656 phase 1).
     */
    private function allowedRoots()
    {
        return ConvertHelperIndependent::buildAllowedRoots($this->imageRoots(), $this->contentDir);
    }

    // ------------------------------------------------------------------
    //  ConvertHelperIndependent::convert()
    // ------------------------------------------------------------------

    public function testConvertAcceptsSourceOutsideDocRootWhenWithinImageRoot()
    {
        $source = $this->uploadsRoot . '/img.jpg';
        $destination = $this->cacheRoot . '/uploads/img.jpg.webp';

        $result = ConvertHelperIndependent::convert(
            $source,
            $destination,
            [],
            null,
            'bogus-converter',      // throws after the sanity checks, proving we got past them
            $this->allowedRoots()
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('There is no converter with id:bogus', $result['msg']);
        $this->assertStringNotContainsString('document root', $result['msg']);
    }

    public function testConvertStillRejectsSourceOutsideAllImageRoots()
    {
        file_put_contents($this->base . '/outside/secret.jpg', 'x');

        $result = ConvertHelperIndependent::convert(
            $this->base . '/outside/secret.jpg',
            $this->cacheRoot . '/uploads/secret.jpg.webp',
            [],
            null,
            'bogus-converter',
            $this->allowedRoots()
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not inside any of the allowed roots', $result['msg']);
    }

    public function testConvertStillRejectsDestinationOutsideCacheAndUploads()
    {
        $result = ConvertHelperIndependent::convert(
            $this->uploadsRoot . '/img.jpg',
            $this->base . '/outside/img.jpg.webp',
            [],
            null,
            'bogus-converter',
            $this->allowedRoots()
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('The path is outside allowed roots', $result['msg']);
    }

    public function testConvertStillRejectsDestinationWithoutWebpExtension()
    {
        $result = ConvertHelperIndependent::convert(
            $this->uploadsRoot . '/img.jpg',
            $this->cacheRoot . '/uploads/img.jpg',
            [],
            null,
            'bogus-converter',
            $this->allowedRoots()
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Destination does not end with .webp', $result['msg']);
    }

    // ------------------------------------------------------------------
    //  ConvertHelperIndependent::getLogFilename()
    // ------------------------------------------------------------------

    public function testGetLogFilenameOutsideDocRootUsesImageRootNaming()
    {
        $logFile = ConvertHelperIndependent::getLogFilename(
            $this->uploadsRoot . '/img.jpg',
            $this->logDir,
            $this->allowedRoots()
        );

        // Source beneath the uploads root but outside the document root:
        // the log is named after the image root instead (#657 keeps the
        // doc-root folder for sources inside the document root).
        $this->assertSame($this->logDir . '/conversions/image-roots/uploads/img.jpg.md', $logFile);
    }

    public function testGetLogFilenameInsideDocRootUsesImageRootNaming()
    {
        file_put_contents($this->docRoot . '/inside.jpg', 'x');

        $logFile = ConvertHelperIndependent::getLogFilename(
            $this->docRoot . '/inside.jpg',
            $this->logDir,
            $this->allowedRoots()
        );

        // #657: the layout is unified on the image-roots naming - also for
        // sources beneath the document root (here they sit in the "index"
        // root, which is the document root in this fixture). The old
        // doc-root naming is only produced by the legacy no-roots path and
        // read back through the fallback (see below).
        $this->assertSame($this->logDir . '/conversions/image-roots/index/inside.jpg.md', $logFile);
    }

    public function testGetLogFilenameWithoutRootsKeepsLegacyDocRootNaming()
    {
        file_put_contents($this->docRoot . '/inside.jpg', 'x');

        // Without allowed roots (the pre-#656 call path), the doc-root
        // anchored checks and naming are preserved for compatibility -
        // including requiring the log dir beneath the document root.
        // (The log dir is created, as it is in real installs after the
        // first conversion - the doc-root check needs it to exist on
        // Windows.)
        $legacyLogDir = $this->docRoot . '/log';
        mkdir($legacyLogDir, 0777, true);
        $logFile = ConvertHelperIndependent::getLogFilename(
            $this->docRoot . '/inside.jpg',
            $legacyLogDir
        );
        $this->assertSame($legacyLogDir . '/conversions/doc-root/inside.jpg.md', $logFile);
    }

    public function testLegacyLogFilenameFindsPreUnificationLogs()
    {
        file_put_contents($this->docRoot . '/inside.jpg', 'x');

        // The legacy helper computes the pre-#657 location, so readers can
        // still find logs written before the unification.
        $legacyLogDir = $this->docRoot . '/log';
        mkdir($legacyLogDir, 0777, true); // as in real installs (see above)
        $this->assertSame(
            $legacyLogDir . '/conversions/doc-root/inside.jpg.md',
            ConvertHelperIndependent::getLegacyLogFilename($this->docRoot . '/inside.jpg', $legacyLogDir)
        );

        // Sources outside the document root have no legacy location.
        $this->assertFalse(
            ConvertHelperIndependent::getLegacyLogFilename($this->uploadsRoot . '/img.jpg', $legacyLogDir)
        );
    }

    public function testGetLogFilenameStillRejectsSourceOutsideAllRoots()
    {
        file_put_contents($this->base . '/outside/secret.jpg', 'x');

        $this->assertFalse(ConvertHelperIndependent::getLogFilename(
            $this->base . '/outside/secret.jpg',
            $this->logDir,
            $this->allowedRoots()
        ));
    }

    public function testGetLogFilenameStillRejectsLogDirOutsideContentDir()
    {
        $this->assertFalse(ConvertHelperIndependent::getLogFilename(
            $this->uploadsRoot . '/img.jpg',
            $this->base . '/outside/log',
            $this->allowedRoots()
        ));
    }

    // ------------------------------------------------------------------
    //  ConvertHelperIndependent::findSource() - the mingled dispatch
    // ------------------------------------------------------------------

    public function testFindSourceMingledOutsideDocRoot()
    {
        // The #614 shape: mingled destination passed with the doc-root rules
        // spelling, on a host where the doc root does not contain the install.
        $source = ConvertHelperIndependent::findSource(
            $this->uploadsRoot . '/img.jpg.webp',
            'mingled',
            'append',
            'doc-root',
            $this->contentDir,
            $this->imageRoots()
        );

        $this->assertSame($this->uploadsRoot . '/img.jpg', $source);
    }

    public function testFindSourceMingledStillRejectsOutsideRoots()
    {
        $source = ConvertHelperIndependent::findSource(
            $this->base . '/outside/img.jpg.webp',
            'mingled',
            'append',
            'doc-root',
            $this->contentDir,
            $this->imageRoots()
        );

        $this->assertFalse($source);
    }

    public function testFindSourceMingledRejectsWebpNextToNonUploadsSource()
    {
        // Per the destination-folder semantics, mingling applies to the uploads
        // folder only. A webp requested next to a source in another root is not
        // a mingled destination - the old code accepted it when the source
        // existed and would have created the webp right next to that source.
        file_put_contents($this->docRoot . '/inside.jpg', 'x');

        $source = ConvertHelperIndependent::findSource(
            $this->docRoot . '/inside.jpg.webp',
            'mingled',
            'append',
            'doc-root',
            $this->contentDir,
            $this->imageRoots()
        );

        $this->assertFalse($source);
    }

    // ------------------------------------------------------------------
    //  WebPRealizer::getDestinationDocRoot() - the nginx full-path variant
    // ------------------------------------------------------------------

    /**
     * The realizer is not bootstrapped; drive the private method through
     * reflection with the state that WodConfigLoader would have set up.
     */
    private function invokeGetDestinationDocRoot($docRoot, $webExpressContentDirAbs, $wodOptions)
    {
        $this->setStaticProperty('WebPExpress\WodConfigLoader', 'docRoot', $docRoot);
        $this->setStaticProperty('WebPExpress\WodConfigLoader', 'webExpressContentDirAbs', $webExpressContentDirAbs);
        $this->setStaticProperty('WebPExpress\WodConfigLoader', 'wodOptions', $wodOptions);

        $_SERVER['SERVER_SOFTWARE'] = 'nginx/1.24.0';
        $method = new ReflectionMethod('WebPExpress\WebPRealizer', 'getDestinationDocRoot');
        $method->setAccessible(true);
        return $method->invoke(null);
    }

    private function setStaticProperty($class, $property, $value)
    {
        $ref = new ReflectionProperty($class, $property);
        $ref->setAccessible(true);
        $ref->setValue(null, $value);
    }

    public function testRealizerAcceptsNginxFullPathOutsideDocRoot()
    {
        // The nginx rules in the README pass xdestination=x$request_filename.
        $_GET['xdestination'] = 'x' . $this->uploadsRoot . '/img.jpg.webp';

        $destination = $this->invokeGetDestinationDocRoot(
            $this->docRoot,
            realpath($this->contentDir),
            ['image-roots' => [['id' => 'uploads', 'url' => 'x', 'abs-path' => $this->uploadsRoot]]]
        );

        $this->assertSame($this->uploadsRoot . '/img.jpg.webp', $destination);
    }

    public function testRealizerStillRejectsNginxFullPathOutsideRoots()
    {
        $_GET['xdestination'] = 'x' . $this->base . '/outside/secret.jpg.webp';

        $this->expectException(SanityException::class);
        $this->expectExceptionMessage('outside allowed roots');

        $this->invokeGetDestinationDocRoot(
            $this->docRoot,
            realpath($this->contentDir),
            ['image-roots' => [['id' => 'uploads', 'url' => 'x', 'abs-path' => $this->uploadsRoot]]]
        );
    }
}
