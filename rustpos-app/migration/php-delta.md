# PHP delta log

PHP (`point-filament`) is frozen: **bug fixes only**. Every fix made to PHP after the baseline below is logged here. The same fix must then be made in Rust, so the two apps behave the same.

## Baseline

| What | Value |
|---|---|
| Frozen code | `point-filament/` as committed in the workspace repo `c:/Users/rakes/Desktop/rustpos`, commit `9efc002` ("updates") |
| Earlier history | `point-filament` had its own git repo at `main @ ce784c95` (2026-12-21, 974 commits). Its `.git` folder is no longer in the workspace, so that history isn't available here. |
| Tag | None yet. The owner chose "not yet" for git tagging. Add tag `php-freeze-baseline` on `9efc002` when approved. |
| Date frozen | 2026-12-23 |

To see what changed in PHP since the freeze:

```bash
git -C c:/Users/rakes/Desktop/rustpos diff 9efc002 -- point-filament/
```

## How to log a fix

Add one row per fix, newest at the bottom. The fix isn't done until the "Rust" column is filled in.

| # | Date | PHP commit | Files changed | What the bug was | Rust (commit / file, or "n/a: not ported yet") | Test proving both match |
|---|---|---|---|---|---|---|
| — | — | — | — | (no fixes yet) | — | — |

Rules:
1. Fix the bug in PHP first. Write the row with the PHP commit.
2. If the fixed code is already ported, fix Rust the same way and add a parity scenario that fails before the fix and passes after.
3. If it isn't ported yet, write "not ported yet". The agent porting that file must read this log first and include the fix.
4. CI (Step 2 onward) fails if any PHP file changed since `9efc002` has no row here.
