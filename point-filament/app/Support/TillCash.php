<?php

namespace App\Support;

use App\Models\Sales\PosSession;
use App\Models\User;
use App\Services\ApprovalPasswords;
use App\Services\CashMovementService;
use App\Services\CurrentContext;
use App\Services\PosSessionService;
use Illuminate\Support\Facades\Auth;

/**
 * Who may see how much cash is in the till drawer at the POS.
 *
 * The drawer's running balance (expected cash, cash sales, cash in/out,
 * refunds, variance) is hidden at the till unless the user holds
 * `pos.view_till_cash` — the cashier counts the drawer blind and the customer
 * never sees it on the screen.
 *
 * Opt-in only: the permission has to be granted to a role (or as a user
 * override) on purpose. It is not in any system role, it is left out of the
 * "all permissions" Full Administrator role (PermissionsAndRolesSeeder), and a
 * full administrator's blanket bypass does not count for it — so by default
 * nobody, in any tenant, sees the figure at the till. Back-office till
 * history keeps its own permissions and is not affected.
 *
 * Without the permission, where opening and closing a till ask for the Till
 * management approval password, entering that password is what shows the
 * figures for that one dialog: the carried-forward opening balance, and the
 * close dialog's expected balance (behindPassword()).
 */
final class TillCash
{
    public const PERMISSION = 'pos.view_till_cash';

    /** Permissions granted only on purpose, never by "all". */
    public const OPT_IN = [self::PERMISSION];

    public static function visibleTo(?User $user = null): bool
    {
        $user ??= Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        // hasPermissionTo() applies the tenant ceiling; the explicit grant
        // check keeps a full administrator's blanket bypass from counting.
        return ! self::normalOnly($user)
            && $user->hasPermissionTo(self::PERMISSION)
            && $user->cachedPermissionNames()->contains(self::PERMISSION);
    }

    public static function normalOnly(?User $user = null): bool
    {
        $user ??= Auth::user();

        return $user instanceof User
            && app(CurrentContext::class)->isTaUser($user);
    }

    /**
     * Whether this user sees the drawer's cash in the Open Till and Close Till
     * dialogs only once a Till management approval password
     * is entered there: they may not see it otherwise, and opening or closing
     * a till asks them for that password (ApprovalPasswords::asks()). Until it
     * is entered the server sends neither the carried-forward opening balance
     * nor the expected balance — see Pos::revealOpeningBalance() and
     * Pos::revealCloseReconciliation().
     */
    public static function behindPassword(?User $user = null): bool
    {
        $user ??= Auth::user();

        return $user instanceof User
            && ! self::visibleTo($user)
            && ! self::normalOnly($user)
            && app(ApprovalPasswords::class)->asks(ApprovalPasswords::POS_TILL_MANAGEMENT, $user);
    }

    /** The expected cash this user may be shown for a session, or null when none. */
    public static function expectedFor(PosSession $session, ?User $user = null): ?float
    {
        $cash = app(CashMovementService::class);

        return match (true) {
            self::visibleTo($user) => $cash->expectedBalance($session),
            self::normalOnly($user) => $cash->normalExpectedBalance($session),
            default => null,
        };
    }

    /**
     * $revealed: the Till management password was just entered for this
     * (behindPassword()), so the figures are shown as to someone who may see
     * them.
     *
     * @param  array{sync_pending: int, sync_issues: array<int, array<string, mixed>>}|null  $sync
     * @return array<string, mixed>
     */
    public static function reconciliationFor(PosSession $session, ?array $sync = null, bool $revealed = false): array
    {
        $reconciliation = app(PosSessionService::class)->reconciliation($session, $sync, self::normalOnly());

        return $revealed ? $reconciliation : self::redact($reconciliation, null, $session);
    }

    /**
     * @param  array{sync_pending: int, sync_issues: array<int, array<string, mixed>>}|null  $sync
     * @return array<string, mixed>
     */
    public static function cashierReconciliationFor(PosSession $session, ?array $sync = null, bool $revealed = false): array
    {
        $reconciliation = app(PosSessionService::class)->reconciliation($session, $sync, true);
        $reconciliation = self::normalCash($reconciliation, $session);

        if (! $revealed && ! self::visibleTo() && ! self::normalOnly()) {
            return self::redact($reconciliation);
        }

        if ($session->cashier_closed_at !== null) {
            $reconciliation['expected_balance'] = (float) $session->cashier_expected_balance;
            $reconciliation['counted_balance'] = (float) $session->cashier_counted_balance;
            $reconciliation['variance'] = round((float) $session->cashier_counted_balance - (float) $session->cashier_expected_balance, 2);
        }

        return $reconciliation;
    }

    public static function redact(?array $reconciliation, ?User $user = null, ?PosSession $session = null): ?array
    {
        if ($reconciliation === null || self::visibleTo($user)) {
            return $reconciliation;
        }

        if ($session !== null && self::normalOnly($user)) {
            return self::normalCash($reconciliation, $session);
        }

        foreach (['sales_cash', 'cash_in', 'cash_out', 'voucher_payouts', 'refunds', 'expected_balance', 'counted_balance', 'variance'] as $key) {
            if (array_key_exists($key, $reconciliation)) {
                $reconciliation[$key] = null;
            }
        }

        $reconciliation['cash_in_lines'] = [];
        $reconciliation['cash_out_lines'] = [];
        // The vouchers stay listed (code, value); only the cash each one took
        // out of the drawer is the manager's.
        if (isset($reconciliation['voucher_encashments'])) {
            $reconciliation['voucher_encashments'] = array_map(
                fn (array $line): array => ['payout' => null] + $line,
                $reconciliation['voucher_encashments'],
            );
        }
        $reconciliation['cash_hidden'] = true;

        return $reconciliation;
    }

    /** @param  array<string, mixed>  $reconciliation
     * @return array<string, mixed>
     */
    private static function normalCash(array $reconciliation, PosSession $session): array
    {
        $cash = app(CashMovementService::class);
        $ta = $cash->taCash($session);
        $reconciliation['opening_balance'] = $cash->normalOpeningBalance($session);
        $reconciliation['sales_cash'] = round((float) $reconciliation['sales_cash'] - $ta['sales'], 2);
        $reconciliation['refunds'] = round((float) $reconciliation['refunds'] - $ta['refunds'], 2);
        $reconciliation['expected_balance'] = $cash->normalExpectedBalance($session);
        $reconciliation['counted_balance'] = null;
        $reconciliation['variance'] = null;
        $reconciliation['normal_only'] = true;

        return $reconciliation;
    }
}
