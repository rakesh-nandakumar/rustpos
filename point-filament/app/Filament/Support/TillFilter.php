<?php

namespace App\Filament\Support;

use App\Models\Returns\ReturnItem;
use App\Models\Sales\Invoice;
use App\Models\Sales\PosSession;
use App\Models\Sales\Till;
use App\Models\Scopes\BranchScope;
use App\Services\CurrentContext;
use Closure;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;

/**
 * The "Till" filter of the sales lists. Each list says how its rows belong to
 * a till: an invoice keeps one, a payment has its shift's, and a return or
 * credit note goes by the sale it came from.
 */
final class TillFilter
{
    /** @param  Closure(Builder, int): mixed  $apply  narrows the list to one till */
    public static function make(Closure $apply): SelectFilter
    {
        return SelectFilter::make('till_id')
            ->label('Till')
            ->options(fn (): array => self::options())
            ->searchable()
            ->query(function (Builder $query, array $data) use ($apply): Builder {
                if (filled($data['value'] ?? null)) {
                    $apply($query, (int) $data['value']);
                }

                return $query;
            });
    }

    /**
     * The tills the user may pick, in every branch they can access.
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        $context = app(CurrentContext::class);
        $query = Till::withoutGlobalScope(BranchScope::class)
            ->whereIn('branch_id', $context->branches()->pluck('id'))
            ->with('branch:id,name')
            ->orderBy('name');

        $context->restrictToAccessibleTills($query, 'tills.id');

        return $query->get()
            ->mapWithKeys(fn (Till $till): array => [
                $till->id => $till->name.($till->branch?->name ? ' — '.$till->branch->name : ''),
            ])
            ->all();
    }

    /**
     * The till's sales, deleted ones too; the list's own query decides which
     * rows show.
     */
    public static function invoiceIds(int $tillId): Builder
    {
        return Invoice::query()
            ->withoutGlobalScope(BranchScope::class)
            ->withTrashed()
            ->where('till_id', $tillId)
            ->select('id');
    }

    /** Returns that took back something sold at the till. */
    public static function returnIds(int $tillId): Builder
    {
        return ReturnItem::query()->whereIn('invoice_id', self::invoiceIds($tillId))->select('return_id');
    }

    /**
     * Payments taken in the till's shifts, and those with no shift that pay
     * one of its sales.
     */
    public static function payments(Builder $query, int $tillId): void
    {
        $session = $query->qualifyColumn('pos_session_id');

        $query->where(fn (Builder $payment) => $payment
            ->whereIn($session, PosSession::query()
                ->withoutGlobalScope(BranchScope::class)
                ->withTrashed()
                ->where('till_id', $tillId)
                ->select('id'))
            ->orWhere(fn (Builder $unshifted) => $unshifted
                ->whereNull($session)
                ->whereHas('claims', fn (Builder $claim) => $claim->whereIn('invoice_id', self::invoiceIds($tillId)))));
    }
}
