<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Inventory\Grn;
use App\Models\Lookups\PaymentMethod;
use App\Models\Purchasing\Supplier;
use App\Models\Purchasing\SupplierPayment;
use App\Models\Scopes\BranchScope;
use App\Services\Storage\TenantStorage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Records supplier payments and applies paid amounts to the supplier ledger without posting till cash. */
class SupplierPaymentService
{
    public function save(SupplierPayment $payment, array $data): SupplierPayment
    {
        return $this->persist($payment, $data, null);
    }

    public function createFromGrn(Grn $grn, array $data): SupplierPayment
    {
        abort_unless(Auth::user()?->hasPermissionTo('isms_grn.access')
            && Auth::user()?->hasPermissionTo('isms_grn.confirm'), 403);
        if (! $grn->isConfirmed() || ! $grn->supplier_id
            || (int) $grn->tenant_id !== app(CurrentContext::class)->tenantId()
            || (int) ($data['supplier_id'] ?? 0) !== (int) $grn->supplier_id
            || (int) ($data['branch_id'] ?? 0) !== (int) $grn->branch_id) {
            throw ValidationException::withMessages(['supplier_id' => 'The GRN payment does not match its confirmed supplier and branch.']);
        }
        $this->assertBranch((int) $grn->branch_id);

        return $this->persist(new SupplierPayment, $data, $grn);
    }

    private function persist(SupplierPayment $payment, array $data, ?Grn $sourceGrn): SupplierPayment
    {
        if (! $sourceGrn) {
            $this->authorize($payment, $payment->exists ? 'edit' : 'create');
        }
        try {
            return DB::transaction(function () use ($payment, $data, $sourceGrn): SupplierPayment {
                if ($payment->exists) {
                    $payment = SupplierPayment::query()->lockForUpdate()->findOrFail($payment->id);
                    if (! $sourceGrn) {
                        $this->authorize($payment, 'edit');
                    }
                }
                $before = $payment->exists ? $payment->attributesToArray() : null;

                $data['grn_id'] = $sourceGrn?->id ?? ($payment->exists ? $payment->grn_id : null);
                $attributes = Validator::make($data, [
                    'supplier_id' => ['required', 'integer'],
                    'branch_id' => ['required', 'integer'],
                    'grn_id' => ['nullable', 'integer'],
                    'payment_method_id' => ['required', 'integer'],
                    'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'],
                    'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                    'status' => ['required', Rule::in(array_keys(SupplierPayment::STATUSES))],
                    'settled_date' => ['nullable', 'required_if:status,paid', 'date_format:Y-m-d', 'after_or_equal:payment_date', 'before_or_equal:today'],
                    'reference' => ['nullable', 'string', 'max:200'],
                    'invoice_reference' => ['nullable', 'string', 'max:200'],
                    'payee' => ['nullable', 'string', 'max:150'],
                    'bank_name' => ['nullable', 'string', 'max:100'],
                    'bank_account' => ['nullable', 'string', 'max:100'],
                    'cheque_number' => ['nullable', 'string', 'max:50'],
                    'cheque_bank' => ['nullable', 'string', 'max:100'],
                    'cheque_branch' => ['nullable', 'string', 'max:100'],
                    'cheque_date' => ['nullable', 'date_format:Y-m-d'],
                    'status_reason' => ['nullable', 'required_if:status,bounced,cancelled', 'string', 'max:2000'],
                    'notes' => ['nullable', 'string', 'max:5000'],
                    'custom_fields' => ['nullable', 'array'],
                ])->validate();

                $this->assertBranch((int) $attributes['branch_id']);
                $supplier = Supplier::withTrashed()->find($attributes['supplier_id']);
                if (! $supplier || ($supplier->trashed() && $payment->supplier_id != $supplier->id)) {
                    throw ValidationException::withMessages(['supplier_id' => 'Choose a supplier from this workspace.']);
                }
                $method = PaymentMethod::find($attributes['payment_method_id']);
                if (! $method || in_array($method->code, PaymentMethod::SYSTEM, true)
                    || (! $method->is_active && $payment->payment_method_id != $method->id)) {
                    throw ValidationException::withMessages(['payment_method_id' => 'Choose an enabled payment method from this workspace.']);
                }
                if ($method->requires_reference && blank($attributes['reference'] ?? null)) {
                    throw ValidationException::withMessages(['reference' => 'A transaction reference is required for this payment method.']);
                }
                $cheque = $method->code === PaymentMethod::CHEQUE || $method->requires_cheque_fields;
                $attributes['active_cheque_key'] = null;
                if ($cheque) {
                    if (blank($attributes['cheque_date'] ?? null)) {
                        $attributes['cheque_date'] = $supplier->chequeMaturityDateFor($attributes['payment_date']);
                    }
                    Validator::make($attributes, [
                        'cheque_number' => ['required'], 'cheque_bank' => ['required'], 'cheque_date' => ['required'],
                        'settled_date' => ['nullable', 'after_or_equal:cheque_date'],
                    ])->validate();
                    $attributes['active_cheque_key'] = hash('sha256', implode('|', array_map(
                        fn ($value): string => mb_strtolower(trim((string) $value)),
                        [$attributes['cheque_bank'], $attributes['bank_account'] ?? '', $attributes['cheque_number']],
                    )));
                } else {
                    if ($attributes['status'] === 'bounced') {
                        throw ValidationException::withMessages(['status' => 'Only a cheque can be marked as bounced.']);
                    }
                    foreach (['cheque_number', 'cheque_bank', 'cheque_branch', 'cheque_date'] as $field) {
                        $attributes[$field] = null;
                    }
                }
                if ($attributes['status'] !== 'paid') {
                    $attributes['settled_date'] = null;
                }
                if (! in_array($attributes['status'], ['bounced', 'cancelled'], true)) {
                    $attributes['status_reason'] = null;
                }

                if ($sourceGrn === null && $before && $before['grn_id'] !== null) {
                    foreach ([
                        'supplier_id', 'branch_id', 'payment_method_id', 'amount', 'payment_date',
                        'reference', 'invoice_reference', 'cheque_number', 'cheque_bank', 'cheque_branch', 'cheque_date',
                    ] as $field) {
                        $unchanged = $field === 'amount'
                            ? (int) round((float) $before[$field] * 100) === (int) round((float) ($attributes[$field] ?? 0) * 100)
                            : (string) ($before[$field] ?? '') === (string) ($attributes[$field] ?? '');
                        if (! $unchanged) {
                            throw ValidationException::withMessages([$field => 'The payment allocation is linked to a confirmed GRN and cannot be changed.']);
                        }
                    }
                }

                // A matching instrument cannot be registered twice, even under another supplier or branch.
                if ($attributes['active_cheque_key'] && SupplierPayment::withoutGlobalScope(BranchScope::class)
                    ->where('active_cheque_key', $attributes['active_cheque_key'])
                    ->when($payment->exists, fn ($query) => $query->whereKeyNot($payment->id))->exists()) {
                    throw ValidationException::withMessages(['cheque_number' => 'This bank, paying account and cheque number are already registered.']);
                }

                $attributes['custom_fields'] = $this->customFields($method, $payment, $data);
                $attachment = $this->upload($data['attachment_upload'] ?? null, 'attachment_upload');
                if ($attachment !== null) {
                    $attributes['attachment_path'] = $attachment;
                } elseif ($data['remove_attachment'] ?? false) {
                    $attributes['attachment_path'] = null;
                }

                if (! $payment->exists) {
                    $attributes['payment_number'] = app(DocumentNumberService::class)->next('supplier_payment');
                }
                $payment->fill($attributes)->save();
                AuditLog::record($before ? 'supplier_payment.updated' : 'supplier_payment.created', $payment, [
                    'before' => $before, 'after' => $payment->attributesToArray(),
                ], description: ($before ? 'Updated ' : 'Recorded ').'supplier payment '.$payment->payment_number.'.');

                $wasPaid = ($before['status'] ?? null) === 'paid';
                $isPaid = $payment->status === 'paid';
                $oldSupplierId = (int) ($before['supplier_id'] ?? 0);
                $oldAmountCents = (int) round((float) ($before['amount'] ?? 0) * 100);
                $newAmountCents = (int) round((float) $payment->amount * 100);
                $paymentChanged = $oldSupplierId !== (int) $payment->supplier_id || $oldAmountCents !== $newAmountCents;

                if ($wasPaid && (! $isPaid || $paymentChanged)) {
                    $oldSupplier = Supplier::withTrashed()->findOrFail($oldSupplierId);
                    app(SupplierService::class)->debit(
                        supplier: $oldSupplier,
                        amount: $oldAmountCents / 100,
                        reference: $payment,
                        note: 'Reversal of payment '.$payment->payment_number.'.',
                    );
                }

                if ($isPaid && (! $wasPaid || $paymentChanged)) {
                    app(SupplierService::class)->credit(
                        supplier: $supplier,
                        amount: (float) $payment->amount,
                        reference: $payment,
                        note: 'Payment: '.$payment->payment_number.($payment->reference ? ' ('.$payment->reference.')' : ''),
                    );
                }

                return $payment->refresh();
            });
        } catch (UniqueConstraintViolationException $error) {
            // Also cover simultaneous attempts, which can both pass the friendly preflight check.
            if (str_contains($error->getMessage(), 'active_cheque_key')) {
                throw ValidationException::withMessages(['cheque_number' => 'This cheque is already registered.']);
            }
            throw $error;
        }
    }

    public function delete(SupplierPayment $payment): void
    {
        $this->authorize($payment, 'delete');
        DB::transaction(function () use ($payment): void {
            $payment = SupplierPayment::query()->lockForUpdate()->findOrFail($payment->id);
            $this->authorize($payment, 'delete');
            $before = $payment->attributesToArray();
            if ($payment->status === 'paid') {
                $supplier = Supplier::withTrashed()->findOrFail($payment->supplier_id);
                app(SupplierService::class)->debit(
                    supplier: $supplier,
                    amount: (float) $payment->amount,
                    reference: $payment,
                    note: 'Reversal of deleted payment '.$payment->payment_number.'.',
                );
            }
            $payment->active_cheque_key = null;
            $payment->save();
            $payment->delete();
            AuditLog::record('supplier_payment.deleted', $payment, ['before' => $before],
                description: 'Deleted supplier payment '.$payment->payment_number.'.');
        });
    }

    private function customFields(PaymentMethod $method, SupplierPayment $payment, array $data): array
    {
        $result = [];
        foreach ($method->isCustom() ? ($method->fields ?? []) : [] as $field) {
            $key = $field['key'];
            $value = $data['custom_fields'][$key] ?? null;
            if (($field['type'] ?? 'text') === 'file') {
                $old = $payment->payment_method_id == $method->id ? ($payment->custom_fields[$key] ?? null) : null;
                $value = $this->upload($data['custom_uploads'][$key] ?? null, "custom_uploads.{$key}") ?? $old;
                $rules = ['nullable', 'string'];
            } else {
                $rules = match ($field['type'] ?? 'text') {
                    'number' => ['nullable', 'numeric'],
                    'dropdown' => ['nullable', 'string', Rule::in($field['options'] ?? [])],
                    default => ['nullable', 'string', 'max:2000'],
                };
            }
            if ($field['required'] ?? false) {
                $rules[] = 'required';
            }
            Validator::make(['custom_fields' => [$key => $value]], ["custom_fields.{$key}" => $rules], [], ["custom_fields.{$key}" => $field['label']])->validate();
            $result[$key] = $value;
        }

        return $result;
    }

    private function upload(mixed $upload, string $field): ?string
    {
        if (is_array($upload)) {
            $upload = reset($upload);
        }
        if ($upload === null || $upload === false || $upload === '') {
            return null;
        }
        $validator = Validator::make(['upload' => $upload], ['upload' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240']]);
        if ($validator->fails()) {
            throw ValidationException::withMessages([$field => $validator->errors()->first('upload')]);
        }
        if (! $upload instanceof UploadedFile) {
            throw ValidationException::withMessages([$field => 'Choose a payment evidence file.']);
        }
        try {
            return app(TenantStorage::class)->putFile('supplier-payments', $upload);
        } catch (\Throwable $error) {
            report($error);
            throw ValidationException::withMessages([$field => 'Payment evidence could not be stored. Check the file storage configuration and available capacity.']);
        }
    }

    private function authorize(SupplierPayment $payment, string $action): void
    {
        abort_unless(Auth::user()?->hasPermissionTo(SupplierPayment::MODULE.'.access')
            && Auth::user()?->hasPermissionTo(SupplierPayment::MODULE.'.'.$action), 403);
        if ($payment->exists) {
            abort_unless((int) $payment->tenant_id === app(CurrentContext::class)->tenantId() && ! $payment->trashed(), 403);
            $this->assertBranch((int) $payment->branch_id);
        }
    }

    private function assertBranch(int $branchId): void
    {
        abort_unless(app(CurrentContext::class)->canAccessBranch($branchId) && Branch::whereKey($branchId)->exists(), 403);
    }
}
