<?php

namespace App\Http\Controllers;

use App\Filament\Support\Perm;
use App\Models\Cheques\Cheque;
use App\Models\Cheques\ChequeAccount;
use App\Services\ChequeService;
use App\Support\Cheque\SriLankanBanks;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A cheque, or a test sheet for lining the printer up, as a bare document with
 * its own `@page` size that sends itself to the printer. Drawn by
 * resources/js/cheque-writer.js, the same as the preview on the Write Cheque
 * page.
 */
class ChequePrintController extends Controller
{
    public function __construct(private readonly ChequeService $cheques) {}

    public function cheque(Request $request): Response
    {
        $cheque = Cheque::query()->with('account')->findOrFail((int) $request->route('cheque'));
        abort_unless($this->cheques->canPrint($cheque), 403);

        $document = $this->document('Cheque '.$cheque->cheque_number, $cheque->account, [
            'cheque' => $cheque->forBrowser(),
            'outline' => false,
        ]);
        $this->cheques->markPrinted($cheque);

        return $document;
    }

    /** Made-up details with the leaf drawn round them, for plain paper. */
    public function test(Request $request): Response
    {
        abort_unless(Perm::can(ChequeAccount::MODULE, 'edit'), 403);
        $account = ChequeAccount::query()->findOrFail((int) $request->route('account'));

        return $this->document('Cheque printer test', $account, [
            'cheque' => [
                'date' => now()->format('Y-m-d'),
                'payee' => 'Sample Payee - not a cheque',
                'amount' => '125750.50',
                'account_payee' => true,
                'crossed' => true,
                'seal' => $account->sealText(),
                'four_digit_year' => ! $account->century_printed,
            ],
            'outline' => true,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function document(string $title, ChequeAccount $account, array $data): Response
    {
        $setup = $account->forBrowser();

        return response()
            ->view('cheques.print', ['title' => $title, 'sheet' => $data + [
                'bank' => [
                    'name' => $account->bank_name,
                    'code' => SriLankanBanks::code($account->bank_key),
                    'layout' => SriLankanBanks::layout($account->bank_key),
                ],
                'setup' => $setup,
                'label' => ['branch' => $setup['branch_name'], 'century' => $setup['century_printed']],
            ]])
            ->header('Cache-Control', 'no-store, private');
    }
}
