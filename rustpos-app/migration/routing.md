# Routing

Which model does which work. Step 6 replaces the defaults below with measured pass rates.

| Tier | Gets |
| --- | --- |
| HAIKU | 30 lines or fewer, no money or stock, and a closure, Blade expression, config key, exporter column, constant, or simple test |
| SONNET | Everything else |
| OPUS | Calculates or writes money or stock; `lockForUpdate`, `DB::transaction`, `Cache::lock`; auth, permissions, encryption, tenancy; over 500 lines |

Escalation: HAIKU fails twice → SONNET fails twice → OPUS fails twice → the owner.

`tools/tag-risk` applies the rule by parsing the PHP. `migration/assignments.csv` holds the plan's named assignments.
Where the two disagree:

- **Services, commands, controllers, and support classes** go whole to the highest tier they contain. A money service also has methods
  that hold money rules without doing arithmetic, such as `PosCheckoutService::quotedPrices`, and those must not be split off.
- **Screens, widgets, and Livewire components** keep the plan's tier, and their units are routed one by one. The ledger's `units` column counts them:
  G generated, H Haiku, S Sonnet, O Opus. `php tools/tag-risk <path>` lists them. An O unit goes to OPUS whatever the file's tier is.
- **Views** keep the plan's tier. OPUS reviews the ones whose `risk` says `money`, because they do arithmetic.
