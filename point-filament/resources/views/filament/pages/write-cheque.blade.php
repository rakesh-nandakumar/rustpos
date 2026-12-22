{{-- The whole form runs in the browser (resources/js/cheque-writer.js): the
     picture redraws as it is typed, and the server is asked only to save.
     Enter moves to the next box. --}}
<x-filament-panels::page>
    <style>
        .cw { --cw-line: #d1d5db; --cw-soft: #f8fafc; --cw-text: #111827; --cw-muted: #6b7280; --cw-box: #fff; color: var(--cw-text); }
        .dark .cw { --cw-line: #3f3f46; --cw-soft: #18181b; --cw-text: #f4f4f5; --cw-muted: #a1a1aa; --cw-box: #27272a; }
        .cw-desk { display: grid; gap: 1.25rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
        @media (min-width: 1200px) { .cw-desk { grid-template-columns: minmax(0, 1fr) minmax(0, 1.05fr); } }
        .cw-card { background: var(--cw-box); border: 1px solid var(--cw-line); border-radius: .75rem; padding: 1.25rem; }
        .cw-grid { display: grid; gap: .85rem 1rem; grid-template-columns: repeat(6, minmax(0, 1fr)); }
        .cw-grid > * { grid-column: span 6; }
        @media (min-width: 640px) { .cw-2 { grid-column: span 2; } .cw-3 { grid-column: span 3; } .cw-4 { grid-column: span 4; } }
        .cw label.cw-label { display: block; font-size: .8125rem; font-weight: 600; margin-bottom: .25rem; }
        .cw-input { width: 100%; min-height: 2.5rem; padding: .45rem .7rem; border: 1px solid var(--cw-line); border-radius: .5rem; background: var(--cw-box); color: var(--cw-text); font-size: .9375rem; }
        .cw-input:focus { outline: 2px solid var(--primary-500, #0e7490); outline-offset: -1px; }
        .cw-input[aria-invalid="true"] { border-color: #dc2626; }
        .cw-input[readonly] { background: var(--cw-soft); color: var(--cw-muted); }
        .cw-amount { font-size: 1.25rem; font-weight: 700; text-align: right; font-variant-numeric: tabular-nums; }
        .cw-words { min-height: 2.5rem; padding: .5rem .7rem; border: 1px dashed var(--cw-line); border-radius: .5rem; background: var(--cw-soft); font-size: .9375rem; }
        .cw-error { color: #dc2626; font-size: .8125rem; margin-top: .2rem; }
        .dark .cw-error { color: #f87171; }
        .cw-note { color: var(--cw-muted); font-size: .8125rem; }
        .cw-ticks { display: flex; flex-wrap: wrap; gap: .5rem 1.5rem; padding-top: .25rem; }
        .cw-tick { display: inline-flex; align-items: center; gap: .5rem; font-size: .9rem; cursor: pointer; }
        .cw-tick input { width: 1.1rem; height: 1.1rem; border-radius: .25rem; }
        .cw-row { display: flex; gap: .5rem; align-items: center; flex-wrap: wrap; }
        .cw-row .cw-input { flex: 1; min-width: 0; }
        .cw-leaf { background: #fff; border-radius: .35rem; box-shadow: 0 1px 6px rgba(0, 0, 0, .25); overflow: hidden; }
        .cw-empty { display: grid; place-items: center; aspect-ratio: 177.8 / 88.9; color: #64748b; }
        .cw-done { background: #ecfdf5; border: 1px solid #6ee7b7; color: #065f46; border-radius: .5rem; padding: .6rem .85rem; font-size: .9rem; }
        .cw-dialog { width: min(42rem, calc(100vw - 2rem)); max-height: calc(100vh - 2rem); overflow: auto; margin: auto; padding: 1.25rem; border: 1px solid var(--cw-line); border-radius: .9rem; background: var(--cw-box); color: var(--cw-text); }
        .cw-dialog::backdrop { background: rgba(0, 0, 0, .5); }
        .cw-dialog h2 { font-size: 1.1rem; font-weight: 700; margin-bottom: .25rem; }
        .cw-nudges { width: 100%; font-size: .875rem; }
        .cw-nudges th { text-align: left; font-weight: 600; padding: .25rem .5rem .25rem 0; }
        .cw-nudges td { padding: .25rem .5rem .25rem 0; width: 34%; }
        .cw-printer { position: fixed; right: 0; bottom: 0; width: 1px; height: 1px; border: 0; opacity: 0; pointer-events: none; }
    </style>

    <div class="cw" wire:ignore x-data="VellixChequeWriter(@js($config))">
        <div class="cw-desk">
            <form class="cw-card" x-ref="form" novalidate x-on:submit.prevent="print()">
                <div class="cw-grid">
                    <div>
                        <label class="cw-label" for="cw-bank">Bank</label>
                        <select id="cw-bank" class="cw-input" data-step x-ref="bank" x-model="bankKey" x-on:change="pickBank()"
                            x-on:keydown.enter.prevent="next($event)" x-bind:aria-invalid="!!errors.bank">
                            <option value="">Choose a bank</option>
                            @foreach ($bankGroups as $group => $options)
                                <optgroup label="{{ $group }}">
                                    @foreach ($options as $key => $name)
                                        <option value="{{ $key }}">{{ $name }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <p class="cw-error" x-show="errors.bank" x-text="errors.bank"></p>
                        <p class="cw-note" x-show="bank && !bank.measured" style="margin-top:.2rem">
                            This bank's leaf has not been measured, so the standard Sri Lankan layout is used. Do a test print first.
                        </p>
                    </div>

                    <div class="cw-4">
                        <label class="cw-label" for="cw-account">Account number</label>
                        <div class="cw-row">
                            <select id="cw-account" class="cw-input" data-step x-model="accountId" x-on:change="pickAccount()"
                                x-on:keydown.enter.prevent="next($event)" x-bind:aria-invalid="!!errors.cheque_account_id">
                                <option value="" x-text="shownAccounts.length ? 'Choose an account' : 'No account saved for this bank'"></option>
                                <template x-for="item in shownAccounts" x-bind:key="item.id">
                                    <option x-bind:value="item.id" x-text="item.label" x-bind:selected="String(item.id) === String(accountId)"></option>
                                </template>
                            </select>
                            @if ($canAddAccount)
                                <x-filament::button type="button" color="gray" icon="heroicon-m-plus" x-on:click="openAccount()">Add</x-filament::button>
                            @endif
                        </div>
                        <p class="cw-error" x-show="errors.cheque_account_id" x-text="errors.cheque_account_id"></p>
                    </div>
                    <div class="cw-2">
                        <label class="cw-label" for="cw-branch">Branch</label>
                        <input id="cw-branch" class="cw-input" readonly tabindex="-1" x-bind:value="current?.branch_name || '-'">
                    </div>

                    <div class="cw-2">
                        <label class="cw-label" for="cw-date">Date</label>
                        <input id="cw-date" type="date" class="cw-input" data-step x-model="form.cheque_date"
                            x-on:keydown.enter.prevent="next($event)" x-bind:aria-invalid="!!errors.cheque_date">
                        <p class="cw-error" x-show="errors.cheque_date" x-text="errors.cheque_date"></p>
                    </div>
                    <div class="cw-2">
                        <label class="cw-label" for="cw-number">Cheque number</label>
                        <input id="cw-number" class="cw-input" data-step inputmode="numeric" maxlength="12" autocomplete="off"
                            x-model="form.cheque_number" x-on:keydown.enter.prevent="next($event)" x-bind:aria-invalid="!!errors.cheque_number">
                        <p class="cw-error" x-show="errors.cheque_number" x-text="errors.cheque_number"></p>
                    </div>
                    <div class="cw-2">
                        <label class="cw-label" for="cw-last">Last print no.</label>
                        <input id="cw-last" class="cw-input" readonly tabindex="-1" x-bind:value="current?.last_number || '-'">
                    </div>

                    <div>
                        <label class="cw-label" for="cw-pay">Pay</label>
                        <input id="cw-pay" class="cw-input" data-step list="cw-payees" maxlength="150" autocomplete="off" x-ref="payee"
                            x-model="form.payee" x-on:keydown.enter.prevent="next($event)" x-bind:aria-invalid="!!errors.payee">
                        <datalist id="cw-payees">
                            @foreach ($payees as $payee)
                                <option value="{{ $payee }}"></option>
                            @endforeach
                        </datalist>
                        <p class="cw-error" x-show="errors.payee" x-text="errors.payee"></p>
                    </div>

                    <div class="cw-3">
                        <label class="cw-label" for="cw-amount">Rs.</label>
                        <input id="cw-amount" class="cw-input cw-amount" data-step inputmode="decimal" placeholder="0.00" autocomplete="off"
                            x-model="form.amount" x-on:change="tidyAmount()" x-on:keydown.enter.prevent="next($event)" x-bind:aria-invalid="!!errors.amount">
                        <p class="cw-error" x-show="errors.amount" x-text="errors.amount"></p>
                    </div>
                    <div class="cw-3">
                        <label class="cw-label" for="cw-details">Cheque details</label>
                        <input id="cw-details" class="cw-input" data-step maxlength="255" autocomplete="off" placeholder="For your record, not printed"
                            x-model="form.details" x-on:keydown.enter.prevent="next($event)">
                        <p class="cw-error" x-show="errors.details" x-text="errors.details"></p>
                    </div>
                    <div>
                        <span class="cw-label" style="display:block;font-size:.8125rem;font-weight:600;margin-bottom:.25rem">Amount in words</span>
                        <div class="cw-words" aria-live="polite" x-text="inWords || ' '"></div>
                    </div>

                    <div class="cw-ticks">
                        <label class="cw-tick"><input type="checkbox" x-model="accountPayee"> Account Pay Only</label>
                        <label class="cw-tick"><input type="checkbox" x-model="crossed"> Cross Cheque</label>
                        <label class="cw-tick"><input type="checkbox" x-model="seal"> Company Seal</label>
                        <label class="cw-tick" title="Leave this off when the leaf already has 20 printed in the year boxes">
                            <input type="checkbox" x-model="fourDigitYear"> Year in four numbers
                        </label>
                    </div>

                    <p class="cw-error" role="alert" x-show="errors.form" x-text="errors.form"></p>
                    <div class="cw-done" role="status" x-show="done" x-cloak>
                        Cheque <b x-text="done?.number"></b> to <b x-text="done?.payee"></b> for Rs. <b x-text="done?.amount"></b> is saved and sent to the printer.
                    </div>

                    <div class="cw-row">
                        <x-filament::button type="submit" icon="heroicon-m-printer" size="lg" x-bind:disabled="busy">Print Cheque</x-filament::button>
                        <x-filament::button type="button" color="gray" icon="heroicon-m-question-mark-circle" x-on:click="$refs.helpDialog.showModal()">How to insert the cheque</x-filament::button>
                        @if ($canSetUpPrinter)
                            <x-filament::button type="button" color="gray" icon="heroicon-m-adjustments-horizontal" x-on:click="openSetup()" x-bind:disabled="!current">Printer setup</x-filament::button>
                        @endif
                    </div>
                </div>
            </form>

            <div class="cw-card">
                <div class="cw-row" style="justify-content:space-between;margin-bottom:.75rem">
                    <b x-text="bank ? bank.short + ' cheque' : 'Cheque'"></b>
                    <span class="cw-note">Black is what will be printed. Grey is already on the leaf.</span>
                </div>
                <div class="cw-leaf">
                    <div x-show="bank" x-html="preview()" data-cheque-preview></div>
                    <div class="cw-empty" x-show="!bank">Choose a bank to see its cheque</div>
                </div>
            </div>
        </div>

        @if ($canAddAccount)
            <dialog class="cw-dialog" x-ref="accountDialog" aria-labelledby="cw-account-title">
                <form class="cw-grid" novalidate x-on:submit.prevent="saveAccount()">
                    <div>
                        <h2 id="cw-account-title">Add a bank account</h2>
                        <p class="cw-note">The account your cheque book belongs to.</p>
                    </div>
                    <div>
                        <label class="cw-label" for="cw-new-bank">Bank</label>
                        <select id="cw-new-bank" class="cw-input" x-model="account.bank_key">
                            @foreach ($bankGroups as $group => $options)
                                <optgroup label="{{ $group }}">
                                    @foreach ($options as $key => $name)
                                        <option value="{{ $key }}">{{ $name }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    </div>
                    <div x-show="account.bank_key === 'other'">
                        <label class="cw-label" for="cw-new-name">Name of the bank</label>
                        <input id="cw-new-name" class="cw-input" maxlength="100" x-model="account.bank_name">
                        <p class="cw-error" x-show="account.errors.bank_name" x-text="account.errors.bank_name"></p>
                    </div>
                    <div class="cw-3">
                        <label class="cw-label" for="cw-new-number">Account number</label>
                        <input id="cw-new-number" class="cw-input" maxlength="40" autocomplete="off" autofocus x-model="account.account_number">
                        <p class="cw-error" x-show="account.errors.account_number" x-text="account.errors.account_number"></p>
                    </div>
                    <div class="cw-3">
                        <label class="cw-label" for="cw-new-branch">Branch</label>
                        <input id="cw-new-branch" class="cw-input" maxlength="100" x-model="account.branch_name">
                    </div>
                    <div>
                        <label class="cw-label" for="cw-new-last">Last cheque number used</label>
                        <input id="cw-new-last" class="cw-input" inputmode="numeric" maxlength="12" placeholder="Optional. The next cheque is numbered from here." x-model="account.last_cheque_number">
                        <p class="cw-error" x-show="account.errors.last_cheque_number" x-text="account.errors.last_cheque_number"></p>
                    </div>
                    <div class="cw-row" style="justify-content:flex-end">
                        <x-filament::button type="button" color="gray" x-on:click="$refs.accountDialog.close()">Close</x-filament::button>
                        <x-filament::button type="submit" x-bind:disabled="busy">Save account</x-filament::button>
                    </div>
                </form>
            </dialog>
        @endif

        @if ($canSetUpPrinter)
            <dialog class="cw-dialog" x-ref="setupDialog" aria-labelledby="cw-setup-title" x-on:close="setup = null">
                <template x-if="setup">
                    <form class="cw-grid" novalidate x-on:submit.prevent="saveSetup(false)">
                        <div>
                            <h2 id="cw-setup-title">Printer setup</h2>
                            <p class="cw-note">Print a test on plain paper and hold it against a cheque leaf. If it is off, type by how many millimetres to move it, then test again. Saved for <b x-text="current?.label"></b>.</p>
                        </div>
                        <div>
                            <label class="cw-label" for="cw-feed">How the cheque goes into the printer</label>
                            <select id="cw-feed" class="cw-input" autofocus x-model="setup.feed">
                                @foreach (\App\Models\Cheques\ChequeAccount::FEEDS as $key => $name)
                                    <option value="{{ $key }}">{{ $name }}</option>
                                @endforeach
                            </select>
                            <p class="cw-note" style="margin-top:.25rem">Use an A4 setting if your printer has no cheque size (178 × 89 mm) to choose.</p>
                        </div>
                        <div class="cw-3">
                            <label class="cw-label" for="cw-x">Move everything right (mm)</label>
                            <input id="cw-x" type="number" step="0.5" class="cw-input" x-model="setup.offset_x">
                            <p class="cw-error" x-show="setup.errors.offset_x" x-text="setup.errors.offset_x"></p>
                        </div>
                        <div class="cw-3">
                            <label class="cw-label" for="cw-y">Move everything down (mm)</label>
                            <input id="cw-y" type="number" step="0.5" class="cw-input" x-model="setup.offset_y">
                            <p class="cw-error" x-show="setup.errors.offset_y" x-text="setup.errors.offset_y"></p>
                        </div>
                        <p class="cw-note">A minus number moves it left or up.</p>
                        <details>
                            <summary style="cursor:pointer;font-weight:600;font-size:.875rem">Move one part only</summary>
                            <table class="cw-nudges">
                                <thead><tr><th></th><th scope="col">Right (mm)</th><th scope="col">Down (mm)</th></tr></thead>
                                <tbody>
                                    @foreach (\App\Models\Cheques\ChequeAccount::FIELDS as $field => $name)
                                        <tr>
                                            <th scope="row">{{ $name }}</th>
                                            @foreach (['x' => 'right', 'y' => 'down'] as $axis => $way)
                                                <td>
                                                    <input type="number" step="0.5" class="cw-input" aria-label="{{ $name }}, {{ $way }}" x-model="setup.nudges.{{ $field }}.{{ $axis }}">
                                                    <p class="cw-error" x-show="setup.errors['nudges.{{ $field }}.{{ $axis }}']" x-text="setup.errors['nudges.{{ $field }}.{{ $axis }}']"></p>
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </details>
                        <label class="cw-tick"><input type="checkbox" x-model="setup.century_printed"> The leaf already has “20” printed in the year boxes</label>
                        <div class="cw-leaf" x-html="setupPreview()"></div>
                        <div class="cw-row" style="justify-content:flex-end">
                            <x-filament::button type="button" color="gray" x-on:click="$refs.setupDialog.close()">Close</x-filament::button>
                            <x-filament::button type="button" color="gray" icon="heroicon-m-printer" x-on:click="saveSetup(true)" x-bind:disabled="busy">Save and test print</x-filament::button>
                            <x-filament::button type="submit" x-bind:disabled="busy">Save</x-filament::button>
                        </div>
                    </form>
                </template>
            </dialog>
        @endif

        <dialog class="cw-dialog" x-ref="helpDialog" aria-labelledby="cw-help-title">
            <h2 id="cw-help-title">How to insert the cheque</h2>
            <div style="margin:.75rem 0" x-html="feedPicture()"></div>
            <ol style="list-style:decimal;padding-left:1.25rem;display:grid;gap:.35rem;font-size:.9rem">
                <li>Tear the leaf off its stub, so only the 7 × 3½ inch cheque is left.</li>
                <li>Put it in the manual (bypass) tray as drawn, with the green arrow pointing into the printer. Close the paper guides against it.</li>
                <li>The picture shows the side that gets printed. Some printers print on the side facing down: mark a plain sheet to see which side yours prints.</li>
                <li>In the print window choose <b>Actual size / 100%</b>, margins <b>None</b>, and turn off headers and footers.</li>
            </ol>
            <div class="cw-row" style="justify-content:flex-end;margin-top:1rem">
                <x-filament::button type="button" autofocus x-on:click="$refs.helpDialog.close()">Close</x-filament::button>
            </div>
        </dialog>

        <iframe class="cw-printer" x-ref="printer" title="Cheque printer" aria-hidden="true" tabindex="-1"></iframe>
    </div>
</x-filament-panels::page>
