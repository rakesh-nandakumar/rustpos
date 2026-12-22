# Routing

Which model does which work. Step 6 replaces the defaults below with measured pass rates.

| Tier | Model used | Gets |
| --- | --- | --- |
| HAIKU | Haiku 5.5 | 30 lines or fewer, no money or stock, and a closure, Blade expression, config key, exporter column, constant, or simple test |
| SONNET | Sonnet 5.6 | Everything else |
| OPUS | Opus 5.6 | Calculates or writes money or stock; `lockForUpdate`, `DB::transaction`, `Cache::lock`; auth, permissions, encryption, tenancy; over 500 lines |

Escalation: HAIKU fails twice → SONNET fails twice → OPUS fails twice → the owner.

`tools/tag-risk` applies the rule. `migration/assignments.csv` holds the plan's named assignments, which win over it,
except that a file which calculates or writes money or stock never drops below OPUS.

The plan names Haiku 5.6. The model available to agents is Haiku 5.5, so that is what HAIKU means here.
