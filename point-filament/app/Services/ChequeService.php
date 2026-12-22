<?php

namespace App\Services;

use App\Models\Cheques\Cheque;
use App\Models\Cheques\ChequeAccount;
use App\Support\Cheque\AmountInWords;
use App\Support\Cheque\SriLankanBanks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Writes, prints and cancels cheques, and keeps the accounts they are drawn on.
 * A register only: no ledger, supplier payment or till cash is moved.
 */
class ChequeService
{
    /** @param  array<string, mixed>  $data */
    public function write(array $data): Cheque
    {
        $this->authorize(Cheque::MODULE, 'create');

        $data = $this->blanksToNull($data);
        $data['amount'] = str_replace([',', ' '], '', (string) ($data['amount'] ?? ''));
        $values = Validator::make($data, [
            'cheque_account_id' => ['required', 'integer'],
            'cheque_date' => ['required', 'date_format:Y-m-d'],
            'payee' => ['required', 'string', 'max:150'],
            'amount' => ['required', 'regex:/^\d{1,10}(\.\d{1,2})?$/', 'numeric', 'gt:0'],
            'cheque_number' => ['required', 'digits_between:1,12'],
            'details' => ['nullable', 'string', 'max:255'],
            'is_account_payee' => ['boolean'],
            'is_crossed' => ['boolean'],
            'has_company_seal' => ['boolean'],
            'four_digit_year' => ['boolean'],
        ], [
            'cheque_account_id.required' => 'Choose the account the cheque is drawn on.',
            'payee.required' => 'Enter who the cheque is paid to.',
            'amount.*' => 'Enter an amount above zero, with up to two decimals.',
            'cheque_number.*' => 'Enter the number printed on the cheque leaf (digits only).',
            'cheque_date.*' => 'Enter the date to print on the cheque.',
        ])->validate();

        try {
            return DB::transaction(function () use ($values): Cheque {
                $account = ChequeAccount::query()->lockForUpdate()->find($values['cheque_account_id']);
                if (! $account || ! $account->is_active) {
                    throw ValidationException::withMessages(['cheque_account_id' => 'Choose an active account from this business.']);
                }

                $cheque = Cheque::create([
                    ...$values,
                    'payee' => trim($values['payee']),
                    'bank_key' => $account->bank_key,
                    'bank_name' => $account->bank_name,
                    'branch_name' => $account->branch_name,
                    'account_number' => $account->account_number,
                    'active_number' => $values['cheque_number'],
                    'amount_in_words' => AmountInWords::make($values['amount']),
                    'status' => Cheque::ISSUED,
                    'print_count' => 0,
                ]);
                $account->update(['last_cheque_number' => $values['cheque_number']]);

                AuditLog::record('cheque.written', $cheque, [
                    'cheque_number' => $cheque->cheque_number,
                    'account' => $account->label(),
                    'payee' => $cheque->payee,
                    'amount' => (string) $cheque->amount,
                ]);

                return $cheque;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'cheque_number' => 'Cheque '.$values['cheque_number'].' was already written on this account. Check the number on the leaf, or cancel the earlier one first.',
            ]);
        }
    }

    public function cancel(Cheque $cheque, string $reason): Cheque
    {
        $this->authorize(Cheque::MODULE, 'cancel');

        return DB::transaction(function () use ($cheque, $reason): Cheque {
            $cheque = Cheque::query()->lockForUpdate()->findOrFail($cheque->id);
            if ($cheque->isCancelled()) {
                return $cheque;
            }

            $cheque->update([
                'status' => Cheque::CANCELLED,
                'active_number' => null,
                'cancel_reason' => trim($reason),
                'cancelled_at' => now(),
                'cancelled_by' => Auth::id(),
            ]);
            AuditLog::record('cheque.cancelled', $cheque, [
                'cheque_number' => $cheque->cheque_number,
                'reason' => $cheque->cancel_reason,
            ]);

            return $cheque;
        });
    }

    /**
     * Whether this user may send the cheque to the printer: anyone who may
     * reprint, and whoever just wrote it, once.
     */
    public function canPrint(Cheque $cheque): bool
    {
        $user = Auth::user();

        if ($user === null || $cheque->isCancelled()) {
            return false;
        }

        return $user->hasPermissionTo(Cheque::MODULE.'.reprint')
            || ((int) $cheque->print_count === 0
                && (int) $cheque->created_by === (int) $user->id
                && $user->hasPermissionTo(Cheque::MODULE.'.create'));
    }

    public function markPrinted(Cheque $cheque): void
    {
        Cheque::query()->whereKey($cheque->id)->update([
            'print_count' => DB::raw('print_count + 1'),
            'last_printed_at' => now(),
        ]);

        if ($cheque->print_count > 0) {
            AuditLog::record('cheque.reprinted', $cheque, [
                'cheque_number' => $cheque->cheque_number,
                'times' => $cheque->print_count + 1,
            ]);
        }
    }

    /** @param  array<string, mixed>  $data */
    public function saveAccount(ChequeAccount $account, array $data): ChequeAccount
    {
        $this->authorize(ChequeAccount::MODULE, $account->exists ? 'edit' : 'create');

        $data = $this->blanksToNull($data);
        $data['account_number'] = trim((string) ($data['account_number'] ?? $account->account_number));
        $values = Validator::make($data + $account->only(['bank_key', 'bank_name']), [
            'bank_key' => ['required', Rule::in(SriLankanBanks::keys())],
            'bank_name' => ['nullable', 'required_if:bank_key,'.SriLankanBanks::OTHER, 'string', 'max:100'],
            'branch_name' => ['nullable', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'max:40'],
            'account_name' => ['nullable', 'string', 'max:100'],
            'seal_text' => ['nullable', 'string', 'max:200'],
            'last_cheque_number' => ['nullable', 'digits_between:1,12'],
            'century_printed' => ['boolean'],
            'feed' => [Rule::in(array_keys(ChequeAccount::FEEDS))],
            'is_active' => ['boolean'],
        ], [
            'bank_key.*' => 'Choose a bank.',
            'bank_name.required_if' => 'Type the name of the bank.',
            'account_number.required' => 'Enter the account number.',
            'last_cheque_number.*' => 'Enter digits only.',
        ])->validate();

        $created = ! $account->exists;

        // Whether the leaf has "20" printed is the bank's doing, until someone
        // says otherwise.
        if ($created && ! array_key_exists('century_printed', $values)) {
            $values['century_printed'] = SriLankanBanks::layout($values['bank_key'])['century'];
        }

        $taken = ChequeAccount::query()
            ->where('bank_key', $values['bank_key'])
            ->where('account_number', $values['account_number'])
            ->when(! $created, fn ($query) => $query->whereKeyNot($account->id))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['account_number' => 'This account is already saved for this bank.']);
        }

        $account->fill($values)->save();
        AuditLog::record($created ? 'cheque_account.created' : 'cheque_account.updated', $account, ['account' => $account->label()]);

        return $account;
    }

    /**
     * How the printer takes this account's leaf: the feed, the overall nudge
     * and a nudge per field, all in millimetres.
     *
     * @param  array<string, mixed>  $data
     */
    public function savePrinterSetup(ChequeAccount $account, array $data): ChequeAccount
    {
        $this->authorize(ChequeAccount::MODULE, 'edit');

        $millimetres = ['required', 'numeric', 'between:-50,50'];
        $rules = [
            'feed' => ['required', Rule::in(array_keys(ChequeAccount::FEEDS))],
            'century_printed' => ['required', 'boolean'],
            'offset_x' => $millimetres,
            'offset_y' => $millimetres,
        ];
        foreach (array_keys(ChequeAccount::FIELDS) as $field) {
            $rules["nudges.{$field}.x"] = $millimetres;
            $rules["nudges.{$field}.y"] = $millimetres;
        }
        $message = 'Enter millimetres between -50 and 50.';
        $values = Validator::make($data, $rules, ['required' => $message, 'numeric' => $message, 'between' => $message])->validate();

        $account->update([
            'feed' => $values['feed'],
            'century_printed' => $values['century_printed'],
            'offset_x' => $values['offset_x'],
            'offset_y' => $values['offset_y'],
            'field_offsets' => $values['nudges'],
        ]);
        AuditLog::record('cheque_account.printer_setup', $account, ['account' => $account->label()]);

        return $account;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function blanksToNull(array $data): array
    {
        return array_map(fn (mixed $value): mixed => is_string($value) && trim($value) === '' ? null : $value, $data);
    }

    private function authorize(string $module, string $action): void
    {
        abort_unless(Auth::user()?->hasPermissionTo($module.'.'.$action) ?? false, 403);
    }
}
