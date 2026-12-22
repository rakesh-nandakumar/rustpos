<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CostTracking
{
    public function mode(): string
    {
        return app(CurrentContext::class)->tenant()?->settingsRow?->cost_tracking_mode ?? 'optional';
    }

    public function enabled(): bool
    {
        return $this->mode() !== 'disabled';
    }

    public function validateReceipt(mixed $cost): ?float
    {
        if (! $this->enabled()) {
            return null;
        }
        if ($cost === null || $cost === '') {
            if ($this->mode() === 'required') {
                throw ValidationException::withMessages(['unit_cost' => 'A purchase cost is required. Enter 0 for verified zero cost.']);
            }

            return null;
        }
        if (! is_numeric($cost) || ! is_finite((float) $cost) || (float) $cost < 0) {
            throw ValidationException::withMessages(['unit_cost' => 'Purchase cost must be a valid non-negative number.']);
        }

        return (float) $cost;
    }

    /** Hidden controls are also enforced on direct model/service writes. */
    public function guard(Model $model, array $fields): void
    {
        if ($this->enabled()) {
            return;
        }
        foreach ($fields as $field) {
            if ($model->exists) {
                $model->setAttribute($field, $model->getRawOriginal($field));
            } else {
                $model->setAttribute($field, null);
            }
        }
    }
}
