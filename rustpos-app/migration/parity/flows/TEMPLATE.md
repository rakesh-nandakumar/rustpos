# Flow list: <wave> <name>

One file per wave (`F.md`, `W1.md` … `W10.md`). A **flow** is one thing a user (or a scheduled job) does that changes data or shows a computed result. Each flow becomes one or more parity scenarios (`../scenarios/<wave>/…`) and, if it has a screen, one Playwright journey.

Drafted by SONNET from the code and `point-filament/docs/`; reviewed and approved by OPUS. Status line at the top: `Status: draft | approved (date)`.

## Rules for writing flows

1. Cover every public entry point in the wave's ledger rows: resource pages and actions, custom pages, controllers, commands, schedule entries.
2. For each flow, list **every rule and branch** you can find in the code: validations, permission checks, calculations (with the formula as written in PHP, including rounding), status changes, numbering, stock and money movements, audit entries, mail and notifications, and errors with their exact message.
3. Cite the source for each rule as `path:line` in point-filament. A rule without a source doesn't count.
4. Name the edge cases worth a scenario: zero, negative, rounding boundaries, limits, missing optional data, permission denied, concurrent use if the code locks.
5. Don't invent behaviour. If the code is unclear, write `UNCLEAR:` and the question.

## Flow entry format

### <ID e.g. W3-GRN-03> <short title>
- **Entry:** screen / action / route / command (ledger path)
- **Actor & permission:** who, and which permission names are checked
- **Preconditions:** data that must exist (fixture rows, settings, open till session…)
- **Steps:** what the user does, in order
- **Rules:**
  - R1 <rule> (`app/Services/GrnService.php:557`)
  - R2 …
- **Outcome:** rows created/changed, documents and numbers issued, stock/money effects, mail/notifications
- **Edge cases → scenarios:** E1 …, E2 …
- **Docs:** `docs/grn-discounts.md` sections that describe this flow, and any place where the doc and the code disagree (code wins; note it)
