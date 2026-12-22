{{--
    The side column of the GRN desk: what the receipt comes to, the bill's
    discounts and expenses, and (for a split payment) what is still to be
    allocated — the way the POS keyboard terminal keeps the bill's totals
    beside it.

    It holds no state of its own: `ed` is the goods grid's editor
    (grn-editor.js announces itself as window.VellixGrnActive and with the
    vellix-grn-editor event), so what is typed here and there is one receipt
    and every total follows at once, with no request to the server.
--}}
<div wire:ignore class="grn-summary" x-data="{ ed: window.VellixGrnActive ?? null }" x-on:vellix-grn-editor.window="ed = $event.detail">
    <template x-if="ed">
        <div class="gs-body">
            <div class="gs-hero" aria-live="polite">
                @if ($costsEnabled)
                    <span class="gs-hero-label">Net purchase total</span>
                    <strong class="gs-hero-value" x-text="ed.money(ed.pricing?.header.net_total)"></strong>
                @else
                    <span class="gs-hero-label">Goods received</span>
                @endif
                <span class="gs-hero-meta" x-text="ed.rows().length + (ed.rows().length === 1 ? ' line · ' : ' lines · ') + ed.unitsText()"></span>
            </div>

            @if ($costsEnabled)
                <dl class="gs-lines">
                    {{-- What is paid for: the free units are not in it, as they are not in Qty. --}}
                    <div><dt>Goods</dt><dd x-text="ed.money(ed.goodsTotal())"></dd></div>
                    <div x-show="ed.pricing?.header.line_discount_total > 0" x-cloak><dt>Line discounts</dt><dd x-text="'−' + ed.money(ed.pricing?.header.line_discount_total)"></dd></div>
                    <div x-show="ed.pricing?.header.bill_discount_total > 0" x-cloak><dt>Bill discounts</dt><dd x-text="'−' + ed.money(ed.pricing?.header.bill_discount_total)"></dd></div>
                    <div x-show="ed.pricing?.header.expense_total > 0" x-cloak><dt>Expenses</dt><dd x-text="'+' + ed.money(ed.pricing?.header.expense_total)"></dd></div>
                    <div x-show="Number(ed.supplierAdjustment || 0) > 0" x-cloak><dt>Supplier adjustment</dt><dd x-text="'−' + ed.money(ed.supplierAdjustment)"></dd></div>
                    <div x-show="ed.prnCreditTotal() > 0" x-cloak><dt>PRN credits</dt><dd x-text="'−' + ed.money(ed.prnCreditTotal())"></dd></div>
                    <div x-show="Number(ed.supplierAdjustment || 0) > 0 || ed.prnCreditTotal() > 0" x-cloak><dt>Final supplier amount</dt><dd x-text="ed.money(ed.paymentDue())"></dd></div>
                    <div x-show="ed.pricing && ed.pricing.header.net_total !== null && Math.abs(ed.stockValue() - ed.pricing.header.net_total) >= 0.01" x-cloak class="gs-aside">
                        <dt>Value added to stock</dt><dd x-text="ed.money(ed.stockValue())"></dd>
                    </div>
                </dl>
                <p class="gs-note" x-show="ed.pricing && ed.pricing.header.net_total === null && ed.rows().length" x-cloak>Some {{ $calculated ? 'supplier' : 'cost' }} prices are missing, so the total is not complete.</p>
                <p class="gs-error" x-show="ed.pricingError" x-text="ed.pricingError" role="alert" x-cloak></p>
                <p class="gs-error" x-show="ed.paymentIssue()" x-text="ed.paymentIssue()" role="alert" x-cloak></p>

                @if ($calculated)
                    <label class="gs-free" x-show="ed.freeUnits() > 0" x-cloak>
                        <span>Free goods spread</span>
                        <select x-model="ed.freeGoods" title="After every discount, the net cost is spread over the units received, free ones included">
                            <option value="item">over their own item</option>
                            <option value="bill">across the whole bill</option>
                        </select>
                    </label>
                @endif

                <template x-if="ed.paymentType === 'split'">
                    <div class="gs-split" :class="ed.paymentAllocationDifference() === 0 ? 'is-even' : 'is-off'">
                        <span>Split payment</span>
                        <strong x-text="ed.paymentAllocationSummary()"></strong>
                    </div>
                </template>

                <section class="gs-section" x-data="{ discountTarget: null }">
                    <div class="gs-section-head">
                        <h3>Bill discounts</h3>
                        <button type="button" class="gs-add" x-on:click="ed.kbAddToList('bill')">+ Add <kbd>F6</kbd></button>
                    </div>
                    @include('filament.forms.grn-discount-rows', ['lineDiscounts' => false, 'scope' => 'ed.'])
                </section>

                <section class="gs-section">
                    <div class="gs-section-head">
                        <h3>Expenses</h3>
                        <button type="button" class="gs-add" x-on:click="ed.kbAddToList('expense')">+ Add <kbd>F7</kbd></button>
                    </div>
                    <div class="gd-discounts">
                        <template x-for="(expense, expenseIndex) in ed.expenses" :key="expenseIndex">
                            <div class="gd-discount gd-expense" data-grn-list-row data-grn-list="expense" :data-grn-index="expenseIndex">
                                <div class="gd-discount-fields">
                                    <input type="text" maxlength="100" data-grn-step="name" placeholder="Transport, loading…" x-model="expense.name" aria-label="Expense">
                                    <input type="text" inputmode="decimal" autocomplete="off" data-grn-step="amount" x-model="expense.amount" aria-label="Amount (Rs.)" class="gd-amount">
                                    <button type="button" tabindex="-1" class="gd-icon gd-remove" x-on:click="ed.expenses.splice(expenseIndex, 1)" aria-label="Remove expense" title="Remove — Ctrl+Del">×</button>
                                </div>
                            </div>
                        </template>
                    </div>
                </section>
            @endif
        </div>
    </template>
</div>
