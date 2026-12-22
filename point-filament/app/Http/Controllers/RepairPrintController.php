<?php

namespace App\Http\Controllers;

use App\Filament\Resources\RepairResource;
use App\Models\Sales\Repair;
use App\Services\CurrentContext;
use App\Support\Invoice\InvoiceBusiness;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RepairPrintController extends Controller
{
    public function __construct(private readonly CurrentContext $context) {}

    public function __invoke(Request $request, mixed $repair): View
    {
        $repair = Repair::query()
            ->with(['invoice', 'invoiceItem', 'customer', 'branch', 'status', 'creator'])
            ->findOrFail((int) $request->route('repair'));

        abort_unless(Auth::check() && RepairResource::canPrint($repair), 403);

        return view('repairs.print', [
            'repair' => $repair,
            'business' => InvoiceBusiness::forTenant($this->context->tenant()),
        ]);
    }
}
