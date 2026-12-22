<?php

namespace Tests\Fixtures;

use App\Models\Branch;
use App\Services\CurrentContext;
use Livewire\Component;

/**
 * A throwaway Livewire component that reports which tenant the PROCESS is
 * bound to and how many branches a tenant-scoped query returns — used by
 * PathTenancyTest to prove that a real Livewire update request through the
 * root-level update endpoint resolves its tenant (persistent middleware).
 * When tenant resolution is missing the render shows "none" and the scoped
 * Branch query returns 0 rows (TenantScope fails closed), so the rendered
 * HTML is a reliable oracle for both failure modes.
 */
class WorkspaceProbe extends Component
{
    public function render()
    {
        return <<<'HTML'
            <div>
                <span id="probe-slug">{{ app(\App\Services\CurrentContext::class)->tenant()?->slug ?? 'none' }}</span>
                <span id="probe-branches">{{ \App\Models\Branch::query()->count() }}</span>
            </div>
        HTML;
    }
}
