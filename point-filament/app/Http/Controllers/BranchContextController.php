<?php

namespace App\Http\Controllers;

use App\Services\CurrentContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class BranchContextController extends Controller
{
    public function __construct(private readonly CurrentContext $context) {}

    /**
     * Switch the operational branch (top-bar selector). Stores the choice in the
     * session; ResolveBranchContext picks it up on subsequent requests.
     */
    public function select(Request $request): RedirectResponse
    {
        $branchId = $request->input('branch_id');

        if ($branchId === null || $branchId === '') {
            $request->session()->forget('selected_branch_id');

            return redirect()->back()->with('branch_changed', true);
        }

        $id = (int) $branchId;

        if ($this->context->branches()->pluck('id')->contains($id)) {
            $request->session()->put('selected_branch_id', $id);
        }

        return redirect()->back()->with('branch_changed', true);
    }
}
