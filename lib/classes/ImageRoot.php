<?php

namespace WebPExpress;

use \WebPExpress\PathHelper;

class ImageRoot
{
    const ABS_PATH_KEY = 'abs-path';
    const REL_PATH_KEY = 'rel-path';

    public $id;
    private $imageRootDef;

    /**
     * Constructor.
     *
     * Image-root definition schema (#696):
     * - "id": the root id ("uploads", "themes", ...)
     * - "url": the URL the root is served under
     * - "abs-path": the absolute path to the root at generation time (always
     *   written by generation)
     * - "rel-path": optional path relative to the document root, written
     *   per root when it can be computed at generation time
     *
     * Legacy definitions carrying only one of "abs-path" / "rel-path" are
     * still accepted by every reader (old wod-options files and stored
     * foundations remain readable until regeneration runs).
     *
     * @param  array  $imageRootDef
     */
    public function __construct($imageRootDef)
    {
        $this->imageRootDef = $imageRootDef;
        $this->id = $imageRootDef['id'];
    }

    /**
     * Get the absolute path of this image root.
     *
     * Preference/fallback rule (shared by every consumer, #696):
     * 1. "rel-path" joined to the current DOCUMENT_ROOT when a rel-path is
     *    present and the document root is available. This keeps a uniform
     *    site move self-healing: the stored rel-path re-joins with the new
     *    document root.
     * 2. "abs-path" when no rel-path can be used (document root unavailable,
     *    or a legacy abs-path-only definition).
     * 3. Throw when neither is available.
     *
     * @throws \Exception In case the definition has no usable path
     */
    public function getAbsPath()
    {
        return self::resolveAbsPath(
            $this->imageRootDef,
            PathHelper::isDocRootAvailable() ? $_SERVER['DOCUMENT_ROOT'] : null
        );
    }

    /**
     * Resolve the absolute path of an image-root definition.
     *
     * @param  array        $def            The image-root definition
     * @param  string|null  $documentRoot   Document root, or null/empty when unavailable
     *
     * @return string
     * @throws \Exception In case the definition has no usable path
     */
    public static function resolveAbsPath($def, $documentRoot = null)
    {
        if (isset($def[self::REL_PATH_KEY]) && self::isUsableDocumentRoot($documentRoot)) {
            return PathHelper::untrailSlash($documentRoot) . '/' . $def[self::REL_PATH_KEY];
        } elseif (isset($def[self::ABS_PATH_KEY])) {
            return $def[self::ABS_PATH_KEY];
        } else {
            if (!isset($def[self::REL_PATH_KEY])) {
                throw new \Exception(
                    'Image root definition in config file is must either have a "rel-path" or "abs-path" property defined. ' .
                    'Probably your system setup has changed. Please re-save WebP Express options and regenerate .htaccess'
                );
            } else {
                throw new \Exception(
                    'Image root definition in config file is defined by "rel-path". However, DOCUMENT_ROOT is unavailable so we ' .
                    'cannot use that (as the rel-path is relative to that. ' .
                    'Probably your system setup has changed. Please re-save WebP Express options and regenerate .htaccess'
                );
            }
        }
    }

    /**
     * Get the rel-path spelling of a definition, for consumers that need the
     * location relative to a document root (for example CacheMover, which
     * locates the old doc-root cache folder by it).
     *
     * Uses the stored "rel-path" when present. For a legacy abs-path-only
     * definition the rel-path is derived from the given document root when
     * the absolute path is beneath it; otherwise null.
     *
     * @param  array        $def
     * @param  string|null  $documentRoot
     *
     * @return string|null
     */
    public static function getRelPathFromDef($def, $documentRoot = null)
    {
        if (isset($def[self::REL_PATH_KEY])) {
            return $def[self::REL_PATH_KEY];
        }
        if (isset($def[self::ABS_PATH_KEY]) && self::isUsableDocumentRoot($documentRoot)) {
            $relPath = PathHelper::getRelDir($documentRoot, $def[self::ABS_PATH_KEY]);
            if (strpos($relPath, '../') !== 0) {
                return $relPath;
            }
        }
        return null;
    }

    /**
     * Has the location described by a definition changed between two
     * snapshots?
     *
     * Storage-form independent: a rel-path <-> abs-path form flip of the
     * same location is not a change. Rules, in order:
     * - both have "rel-path": compare rel-paths (the move-resilient primary;
     *   equal rel-paths describe the same location when a site moves);
     * - else both have "abs-path": compare absolute paths;
     * - else one side only has "rel-path": resolve it against the document
     *   root that was current for that side and compare with the other
     *   side's "abs-path";
     * - not comparable: count as changed (fail safe).
     *
     * @param  array         $storedDef
     * @param  array         $currentDef
     * @param  string|null   $storedDocumentRoot   Document root when the stored def was saved
     * @param  string|null   $currentDocumentRoot  Current document root
     *
     * @return boolean
     */
    public static function locationChanged($storedDef, $currentDef, $storedDocumentRoot = null, $currentDocumentRoot = null)
    {
        if (!is_array($storedDef) || !is_array($currentDef)) {
            return true;
        }

        $storedRel = isset($storedDef[self::REL_PATH_KEY]) ? $storedDef[self::REL_PATH_KEY] : null;
        $currentRel = isset($currentDef[self::REL_PATH_KEY]) ? $currentDef[self::REL_PATH_KEY] : null;
        $storedAbs = isset($storedDef[self::ABS_PATH_KEY]) ? $storedDef[self::ABS_PATH_KEY] : null;
        $currentAbs = isset($currentDef[self::ABS_PATH_KEY]) ? $currentDef[self::ABS_PATH_KEY] : null;

        if (($storedRel !== null) && ($currentRel !== null)) {
            return (self::normalizePathForComparison($storedRel) !== self::normalizePathForComparison($currentRel));
        }
        if (($storedAbs !== null) && ($currentAbs !== null)) {
            return (self::normalizePathForComparison($storedAbs) !== self::normalizePathForComparison($currentAbs));
        }

        // The storage form flipped (rel-path <-> abs-path). Compare the
        // actual locations: resolve the rel-path spelling against the
        // document root that was current when it was stored.
        if (($currentAbs !== null) && ($storedRel !== null) && self::isUsableDocumentRoot($storedDocumentRoot)) {
            $resolvedStoredAbs = PathHelper::relPathToAbsPath($storedRel, $storedDocumentRoot);
            return (self::normalizePathForComparison($resolvedStoredAbs) !== self::normalizePathForComparison($currentAbs));
        }
        if (($storedAbs !== null) && ($currentRel !== null) && self::isUsableDocumentRoot($currentDocumentRoot)) {
            $resolvedCurrentAbs = PathHelper::relPathToAbsPath($currentRel, $currentDocumentRoot);
            return (self::normalizePathForComparison($storedAbs) !== self::normalizePathForComparison($resolvedCurrentAbs));
        }

        // not comparable - count it as changed (fail safe)
        return true;
    }

    /**
     * Do two sets of image-root definitions describe different locations?
     * Uses locationChanged() per root id, so both consumers (drift detection
     * and the outdated-rules check) share the same semantics (#696). Root ids
     * missing on either side count as a difference.
     *
     * @param  array         $storedDefs
     * @param  array         $currentDefs
     * @param  string|null   $storedDocumentRoot
     * @param  string|null   $currentDocumentRoot
     *
     * @return boolean
     */
    public static function definitionSetsHaveDifferentLocations(
        $storedDefs,
        $currentDefs,
        $storedDocumentRoot = null,
        $currentDocumentRoot = null
    ) {
        if (!is_array($storedDefs) || !is_array($currentDefs)) {
            return true;
        }
        $storedById = [];
        foreach ($storedDefs as $def) {
            if (is_array($def) && isset($def['id'])) {
                $storedById[$def['id']] = $def;
            }
        }
        $currentIds = [];
        foreach ($currentDefs as $def) {
            if (!is_array($def)) {
                return true;
            }
            if (!isset($def['id'])) {
                continue;
            }
            $currentIds[$def['id']] = true;
            if (!isset($storedById[$def['id']])) {
                return true;
            }
            if (self::locationChanged($storedById[$def['id']], $def, $storedDocumentRoot, $currentDocumentRoot)) {
                return true;
            }
        }
        foreach ($storedById as $storedId => $storedDef) {
            if (!isset($currentIds[$storedId])) {
                return true;
            }
        }
        return false;
    }

    private static function isUsableDocumentRoot($documentRoot)
    {
        return (is_string($documentRoot) && ($documentRoot !== ''));
    }

    private static function normalizePathForComparison($path)
    {
        $normalized = PathHelper::backslashesToForwardSlashes($path);
        $normalized = PathHelper::fixDoubleSlash($normalized);
        $normalized = PathHelper::canonicalize($normalized);
        $normalized = PathHelper::untrailSlash($normalized);
        if (DIRECTORY_SEPARATOR === '\\') {
            $normalized = strtolower($normalized);
        }
        return $normalized;
    }
}
