# 013 — Config file debt: changes deferred to the next forced config migration

**Priority:** P1
**Status:** done
**Type:** code, docs
**Opened:** 2026-12-22

**Executed 2026-12-28 (#665):** migration 21 moves both entries into
`environment-when-config-was-saved` (values moved, not re-stamped, so drift
detection keeps comparing against the actual last-save environment across
the update), `Config::saveConfigurationFile()` writes only the new
placement and unsets the legacy top-level keys, and the readers
(`Config::getStoredPathsUsedInHtaccess()`, `EnvironmentCheck::getStoredSnapshot()`)
read tolerantly - group placement first, legacy top-level as fallback - for
configs that reach the new code before the migration has run. Nothing
writes the legacy placement anymore.

## Problem

`config.json` has structural placements that are wrong. Each of them alone is
not worth forcing a config migration (`WEBPEXPRESS_MIGRATION_VERSION` is 18;
a bump runs a migration on every install at once), so they are deliberately
deferred and batched into the next migration that is forced for other
reasons. Until that happens, new code must tolerate the current placements.

## The deferred list

Execute all of these in the next forced config migration (and keep this list
growing with future structural config changes instead of forcing immediate
migrations):

1. **Move `document-root` into `environment-when-config-was-saved`.** It
   describes the save-time environment and belongs in that group, but it is
   currently written to the config's top level
   (`lib/options/submit.php` writes `$config['document-root']` instead of
   `$config['environment-when-config-was-saved']['document-root']`).
   Update: since the #659 work, new saves write the entry *inside* the group
   (the save funnel stamps a fresh environment group on every save); the
   migration therefore only needs to move the legacy top-level values.
   The drift check reads both placements tolerantly until the migration
   has run.
2. **Move `paths-used-in-htaccess` into `environment-when-config-was-saved`
   as well.** It is the same kind of save-time snapshot (what the
   `.htaccess` rules embed), compared against fresh values by
   `HTAccessRules::arePathsUsedInHTAccessOutdated2()` and by the
   "Wordpress paths have changed" warning in `lib/options/page-messages.php`.
   Update the three code sites together: the write in
   `Config::saveConfigurationFile()`, and the two reads.

## Rules for the ledger

- Read tolerantly, write the new layout: any code that starts consuming
  these properties before the migration must handle the old placement.
- A migration batching these entries moves the values (not just re-writes
  them), so drift checks keep working across the update.
- Do not add items here that change behaviour - this ledger is only for
  structure and placement.

## Links

- #656 and [../triage/path-issues.md](../triage/path-issues.md) — the
  drift-recovery work that made these placements matter.
