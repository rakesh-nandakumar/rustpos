<?php

namespace App\Support;

use App\Services\CurrentContext;
use Illuminate\Support\Facades\Auth;

/**
 * Names the unsaved-work draft a terminal or form keeps in the browser's
 * localStorage (see window.VellixDraft in
 * resources/views/filament/partials/draft-storage-script.blade.php).
 *
 * localStorage is per origin, and in path-based tenancy every workspace shares
 * one origin — so the key carries the tenant, and the user (a shared till PC
 * must never hand one cashier's half-rung cart to the next login). Terminals
 * whose lots, prices and stock are branch-scoped add the branch too, so a draft
 * is only ever put back in front of the branch it was built for.
 */
final class DraftKey
{
    /** Session list of draft keys the next rendered page should wipe. */
    private const CLEAR_SESSION_KEY = 'vellix_draft_clear';

    public static function for(string $surface, ?int $branchId = null): string
    {
        return implode('.', array_filter([
            'vellix.draft',
            $surface,
            't'.(app(CurrentContext::class)->tenantId() ?? 0),
            'u'.(Auth::id() ?? 0),
            $branchId !== null ? 'b'.$branchId : null,
        ]));
    }

    /**
     * The owner key of the till sales waiting on this device to reach the
     * server (resources/views/filament/partials/pos-outbox-script.blade.php).
     *
     * Same tenant + user rule as a draft, for the same reasons: one origin is
     * shared by every workspace in path tenancy, and a shared till PC must
     * never flush, show or print one cashier's sales as another's.
     */
    public static function outbox(): string
    {
        return self::for('pos.outbox');
    }

    /**
     * Ask the next page that renders to delete a draft — for the moment a
     * Livewire form saves and redirects away. The browser holds the draft, so
     * the server can only leave a note for it; the note rides the session (not
     * flash) so an unrelated background request cannot age it out before the
     * redirect target has loaded.
     */
    public static function clearOnNextPage(string $key): void
    {
        session()->push(self::CLEAR_SESSION_KEY, $key);
    }

    /**
     * @return array<int, string>
     */
    public static function pullCleared(): array
    {
        return array_values(array_unique((array) session()->pull(self::CLEAR_SESSION_KEY, [])));
    }
}
