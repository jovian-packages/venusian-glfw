---
type: Runbook
title: Testing
description: What the suite checks, and how one test file is run.
resource: tests/
tags: [glfw, pest]
status: draft
generated: { by: claude-sonnet/5.5, at: 2026-12-02T20:48:46Z }
sources:
  - id: tests
    resource: tests/
    title: tests/
---

# Steps

* Tests check what GLFW's own calls read back. Nothing depends on the machine's screens, and no window suite is run.
* A change is checked by the one test file it touches: `zhp -d pcov.enabled=0 -d memory_limit=128M vendor/bin/pest tests/<File>.php`.
* `tests/Pest.php` gives every test a framework core with topside and this package registered, `glfw` named in `windows.default`. A window a test opens is hidden.
* The suite's composer resolves topside through `venusian/topside` in `require-dev`. In a workbench beside the local trees, `venusian/topside` and `venusian/framework` come in as path repositories.
* `deprecated-tests/` holds the earlier stager's tests. They are not run.
