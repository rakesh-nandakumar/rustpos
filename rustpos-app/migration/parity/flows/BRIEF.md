# Brief for drafting a flow list

You draft the flow list for one part of a wave. A Laravel 12 + Filament 5 multi-tenant POS (`point-filament`) is being rewritten in Rust and must behave identically. The Rust code and the parity tests are both written from your list: a rule you miss can silently break in the new app, and a rule you invent becomes a false test. Completeness and exact sources matter more than polish.

## Paths

- PHP source, **read only**: `C:/Users/rakes/Desktop/rustpos/point-filament`
- Migration folder: `C:/Users/rakes/Desktop/rustpos/rustpos-app/migration`
- Format and rules: `parity/flows/TEMPLATE.md`. A finished example of the expected depth: `parity/flows/W3.md` (read its GRN-03 and GRN-07 entries).
- You write only the one file your task names.

## How to work

1. List your ledger rows: `awk -F'\t' 'NR>1 && $3=="<WAVE>" && $9=="todo" && $2!="test-case"{print $2, $6, $7, $8}' ledger.tsv`. If your task covers part of a wave, keep to its part.
2. Read the services in full first; they hold most rules. Then the resources, pages, concerns, controllers, commands, mail, Blade and JS. For calculations done in the browser, list them and say whether the server recalculates or trusts them.
3. When your code calls a service that belongs to another wave, record the call and its visible effect, not its internals.
4. Read the matching docs in `point-filament/docs/`. Where doc and code disagree, the code wins; note it.
5. Compare with the wave's tests in `tests/`: each behaviour a test asserts should appear in your list.
6. Write the file as you go, in several edits, so nothing is lost if you are cut off.

## Writing

- Open every line you cite. Write sources as `path:line`. You may define short names for paths at the top of the file (`**GS** = app/Services/GrnService.php`); give full paths where two files share a name.
- Give calculations as the PHP does them: order of operations, rounding calls, casts. Quote user-facing messages exactly.
- Commands and scheduled jobs have no "Actor & permission" line.
- Don't fix bugs in the list. Describe what the code does, and put the item in "Suspected PHP bugs".
- Unclear code: write `UNCLEAR:` and the question.

File layout: title, `Status: draft`, short names, contents (ids and titles), shared rules, flows, then these four sections:
`## Doc disagreements`, `## Suspected PHP bugs` (what happens, source, suggested fix), `## UNCLEAR`, `## Coverage` (each ledger path of your part mapped to flow ids, or a one-line reason why it has no flow).

Before you finish, run `php tools/check-citations.php parity/flows/<file>.md` and fix what it reports.

## Limits

Read, and write your one file. Don't run artisan, database or setup commands, or other PHP scripts. Don't start other agents. Don't commit.

## Your reply

Under 200 words: number of flows and rules, the suspected bugs ranked by harm (one line each), and any ledger path without coverage.
