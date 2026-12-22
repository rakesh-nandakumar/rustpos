<?php

namespace App\Services\Pos;

use App\Models\Sales\QueuedSale;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Tells the people who can fix a refused sale that there is one.
 *
 * A sale that needs review is money and stock that have left the shop without
 * a matching invoice, so this is not optional furniture: it goes to everyone
 * in the tenant who may resolve it, as a database notification they see in the
 * panel's bell the next time they look.
 */
class QueuedSaleAlert
{
    public const RESOLVE_PERMISSION = 'pos_sync_issues.resolve';

    public function raise(QueuedSale $sale): void
    {
        // The sale is already safely parked by the time this runs; a failure
        // to notify must never undo that or hide the sale's own error.
        try {
            $recipients = $this->recipients();

            if ($recipients->isEmpty()) {
                return;
            }

            $who = $sale->cashier?->name ?? 'A cashier';
            $ref = $sale->reference ?: $sale->uuid;

            Notification::make()
                ->title('A till sale needs review')
                ->body("{$who}'s sale {$ref} could not be posted: ".($sale->error ?: 'unknown reason'))
                ->warning()
                ->sendToDatabase($recipients);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @return Collection<int, User> */
    private function recipients(): Collection
    {
        return User::query()->get()
            ->filter(fn (User $user): bool => $user->isActive() && $user->hasPermissionTo(self::RESOLVE_PERMISSION))
            ->values();
    }
}
