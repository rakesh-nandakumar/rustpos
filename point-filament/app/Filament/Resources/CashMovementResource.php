<?php

namespace App\Filament\Resources;

/**
 * Ported from App\Http\Controllers\Isms\CashMovementController
 * (docs/migration-plan.md Phase 5). Read-only: the source controller exposes
 * `index` and nothing else — cash movements are only ever written by
 * CashMovementService (POS withdraw/cash-in, automatic sale/refund takes), so
 * there is deliberately no create/edit/delete surface here to port.
 *
 * The source's own visibility rule is reproduced in getEloquentQuery():
 * movements are filtered to sessions whose branch is in the current user's
 * accessible branch list, and capped at the same 500 rows.
 *
 * DISABLED: Converted to CashMovementsReport page (Reports section)
 * See: app/Filament/Pages/Reports/CashMovementsReport.php
 */
