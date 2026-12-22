<?php

namespace App\Http\Controllers;

use App\Models\CancelledCart;
use App\Models\Sales\PosSession;
use App\Services\CurrentContext;
use Illuminate\Http\Request;

class CancelledCartController extends Controller
{
    public function __invoke(Request $request)
    {
        $tenant = app(CurrentContext::class)->tenant();
        $session = PosSession::find($request->input('pos_session_id'));

        CancelledCart::create([
            'tenant_id' => $tenant->id,
            'branch_id' => $session?->branch_id ?? auth()->user()?->default_warehouse_id,
            'pos_session_id' => $request->input('pos_session_id'),
            'till_id' => $request->input('till_id'),
            'user_id' => auth()->id(),
            'cart_items' => $request->input('cart_items'),
            'total_amount' => $request->input('total_amount', 0),
            'item_count' => $request->input('item_count', 0),
        ]);

        return response()->json(['success' => true]);
    }
}
