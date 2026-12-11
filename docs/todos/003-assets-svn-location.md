# 003 — `assets/` location in SVN

**Priority:** P1
**Status:** investigating
**Type:** investigate
**Opened:** 2026-12-11

## Problem

`assets/` contains WordPress.org directory artwork (banner, icon, screenshots).
In the plugin SVN repository, this artwork belongs in the repository root
(`/assets/`), next to `trunk/` and `tags/`. The current publish flow copies the
whole repository into `trunk/`, which would place it at `trunk/assets/`.

## Direction

Confirm where the live artwork actually is before changing anything. This may be
a documentation-only fix (if the artwork is uploaded separately) or a change to
the copy step.

## Tasks

- [ ] Inspect the SVN root: `svn ls https://plugins.svn.wordpress.org/webp-express/`
      and check for a root-level `assets/`.
- [ ] Compare with the live banner, icon and screenshots on the plugin page.
- [ ] If wrong, copy `assets/` to the SVN root and stop copying it into `trunk/`.
- [ ] Record the correct destination in the publishing document.

## Notes

Do not assume the current flow is wrong; verify first. This connects to 002.
