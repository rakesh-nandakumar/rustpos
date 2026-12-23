# Model routing

Which model does each piece of work. The goal is the cheapest model that gets it right the first time. The ledger (Step 2) stores a code per item (`HAIKU`, `SONNET`, `OPUS`). This file explains the codes.

## The models

| Code | Model (Agent tool `model`) | Does | Never does |
|---|---|---|---|
| `HAIKU` | Haiku (`haiku`) | Runs scripts and summarises output. Fills small, fully specified `TODO`s by following a recipe word for word: visibility, permission, option and label closures; simple Blade expressions; config keys; exporter columns; constants; ledger bookkeeping. | Anything that calculates or writes money or stock; anything that needs reasoning across more than one file; judgement calls |
| `SONNET` | Sonnet (`sonnet`) | Medium coding with clear specs: non-money services, screens, handlers, commands, tests, Playwright journeys, scenarios, React display components, compile-error fixes, screenshot-diff pre-screening. | Calculating or writing money, stock, locks or security (may *display* that data) |
| `OPUS` | Opus (`opus`), the main session | Architecture, foundation, generators, recipes, worked examples. Every piece of code that calculates or writes money or stock, takes locks, or handles auth/permissions/encryption/tenancy. The POS, big reports, reviews of money-path code, escalations. | Routine work a cheaper model passes |
| `YOU` | The owner | 5 checkpoints, hardware QA, final sign-off | — |

Fable is not used unless the owner approves it (as an optional second reviewer for the 6 riskiest services).

## Default rule (first match wins)

1. **OPUS** if the code:
   - writes or calculates a money or stock value, or
   - uses `lockForUpdate`, `DB::transaction`, `Cache::lock`, or raw SQL that writes, or
   - touches auth, permissions, encryption or tenancy, or
   - is over 500 lines.
2. **Never HAIKU** if it contains raw SQL (`DB::raw`, `selectRaw`, `whereRaw`, `DB::select`, `DB::statement` and similar). Raw SQL needs a MySQL and a PostgreSQL variant (`AGENT_GUIDE.md` rule 8), so it goes to SONNET at least.
3. **HAIKU** if it is ≤30 lines, has no money/stock keywords, and is one of: a closure, a Blade expression, a config key, an exporter column, a constant, a simple test.
4. **SONNET** for everything else.

The keyword lists live in `migration/tools/tag-risk.php`, so the rule is applied by a script, not by judgement. Two refinements, set after the first ledger run:
- **Scope bypasses** (`withoutGlobalScope(...)`) don't route a whole file to OPUS. Each call site maps onto the Step 4 scoped-query layer by recipe, and is flagged `scope=N` for OPUS review.
- **Ported tests:** translating a test copies its expected values rather than computing them, and parity plus `cargo mutants` catch hollow tests. So test cases go to HAIKU (≤60 lines, no Livewire, no money/stock words), OPUS (tests of locking or concurrency) or SONNET (the rest). New tests that OPUS writes for its own money/stock code stay with OPUS.

Decisions that override the script (classification, retire/decide) go in `migration/ledger-overrides.tsv`, which `ledger.php` applies every time it regenerates the ledger.

## Escalation ladder

Each model gets **2 tries** at a task, then the task moves up one level:

`HAIKU` → `SONNET` → `OPUS` → `YOU` (plus Fable, if approved)

A "try" means: write the code, then run the gates (`cargo test`, parity, Playwright, fuzz, mutants as applicable). A task never loops at the same level.

## Pilot results (Step 6)

Filled in after the routing pilot. A packet type stays on Haiku only if Haiku passes ≥90% on the first try across 15 samples; otherwise it moves to Sonnet. The same test decides Sonnet vs Opus on 10 borderline packets.

| Packet type | Samples | HAIKU first-try pass | SONNET first-try pass | Final route |
|---|---|---|---|---|
| (pending Step 6) | | | | |
