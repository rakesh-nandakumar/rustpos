<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Finance\Expense;
use App\Models\Finance\ProfitEntry;
use App\Models\Lookups\PaymentMethod;
use App\Services\Storage\TenantStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProfitEntryService
{
    public function save(ProfitEntry $entry, array $data): ProfitEntry
    {
        $this->authorize($entry, $entry->exists ? 'edit' : 'create');
        $date = $entry::DATE_COLUMN;
        $rules = [
            'category_id' => ['required', 'integer'], 'branch_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'],
            $date => ['required', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:2000'], 'reference' => ['nullable', 'string', 'max:100'],
            'payment_status' => ['required', Rule::in(array_keys($entry::PAYMENT_STATUSES))],
            'payment_method_id' => ['nullable', 'integer'],
        ];
        if ($entry instanceof Expense) {
            $data['is_template'] = $entry->exists ? $entry->is_template : (bool) ($data['is_template'] ?? false);
            $rules += ['is_template' => ['boolean'], 'is_active' => ['sometimes', 'boolean'],
                'recurrence' => [$data['is_template'] ? 'required' : 'nullable', Rule::in(array_keys(Expense::RECURRENCES))]];
            if (! $data['is_template']) {
                $data['recurrence'] = null;
            }
        }
        $attributes = Validator::make($data, $rules)->validate();
        $this->assertBranch((int) $attributes['branch_id']);
        $category = $entry::CATEGORY::find($attributes['category_id']);
        if (! $category || (! $category->is_active && (! $entry->exists || $entry->category_id != $category->id))) {
            throw ValidationException::withMessages(['category_id' => 'Choose an active category from this workspace.']);
        }
        if (filled($attributes['payment_method_id'] ?? null)) {
            $method = PaymentMethod::find($attributes['payment_method_id']);
            if (! $method || ((! $method->is_active || in_array($method->code, PaymentMethod::SYSTEM, true)) && (! $entry->exists || $entry->payment_method_id != $method->id))) {
                throw ValidationException::withMessages(['payment_method_id' => 'Choose an active payment method from this workspace.']);
            }
        }
        $upload = $data['attachment_upload'] ?? null;
        if (is_array($upload)) {
            $upload = reset($upload);
        }
        if ($upload instanceof UploadedFile) {
            Validator::make(['attachment_upload' => $upload], ['attachment_upload' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240']])->validate();
            try {
                $attributes['attachment_path'] = app(TenantStorage::class)->putFile('profit-attachments', $upload);
            } catch (\Throwable $error) {
                throw ValidationException::withMessages(['attachment_upload' => $error->getMessage()]);
            }
        } elseif ($data['remove_attachment'] ?? false) {
            $attributes['attachment_path'] = null;
        }

        return DB::transaction(function () use ($entry, $attributes): ProfitEntry {
            if ($entry->exists) {
                $entry = $entry::query()->lockForUpdate()->findOrFail($entry->id);
                $this->authorize($entry, 'edit');
            }
            // Recheck under the same row lock used by category deletion.
            $category = $entry::CATEGORY::lockForUpdate()->find($attributes['category_id']);
            if (! $category || (! $category->is_active && (! $entry->exists || $entry->category_id != $category->id))) {
                throw ValidationException::withMessages(['category_id' => 'Choose an active category from this workspace.']);
            }
            $entry->fill($attributes);
            if ($entry instanceof Expense && $entry->is_template && (! $entry->exists || $entry->isDirty(['expense_date', 'recurrence']))) {
                $entry->next_occurrence_date = app(RecurringExpenseService::class)->firstPendingDate($entry);
            }
            $entry->save();
            AuditLog::record($entry instanceof Expense ? 'expense.saved' : 'other_income.saved', $entry, ['amount' => $entry->amount, 'date' => $entry->{$entry::DATE_COLUMN}->toDateString()]);
            if ($entry instanceof Expense && $entry->is_template) {
                app(RecurringExpenseService::class)->generate($entry);
            }

            return $entry->refresh();
        });
    }

    public function delete(ProfitEntry $entry): void
    {
        $this->authorize($entry, 'delete');
        $entry->delete();
        AuditLog::record($entry instanceof Expense ? 'expense.deleted' : 'other_income.deleted', $entry, ['amount' => $entry->amount]);
    }

    private function authorize(ProfitEntry $entry, string $action): void
    {
        abort_unless(Auth::user()?->hasPermissionTo($entry::MODULE.'.access') && Auth::user()?->hasPermissionTo($entry::MODULE.'.'.$action), 403);
        if ($entry->exists) {
            abort_unless((int) $entry->tenant_id === app(CurrentContext::class)->tenantId(), 403);
            $this->assertBranch((int) $entry->branch_id);
        }
    }

    private function assertBranch(int $branchId): void
    {
        abort_unless(app(CurrentContext::class)->canAccessBranch($branchId) && Branch::query()->whereKey($branchId)->exists(), 403);
    }
}
