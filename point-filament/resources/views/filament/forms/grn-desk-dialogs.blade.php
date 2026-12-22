{{--
    The GRN desk's three dialogs, inside the editor's Alpine scope
    (grn-items-table.blade.php): the keys sheet (F1), barcode labels (F9) and
    the approval password a locked price asks for.
--}}

{{-- Keys (F1) ── --}}
<div class="gd-modal" x-show="helpOpen" x-cloak x-on:click.self="helpOpen = false" role="dialog" aria-modal="true" aria-labelledby="gd-keys-title">
    <div class="gd-dialog gd-dialog-wide">
        <div class="gd-dialog-head">
            <h3 id="gd-keys-title">Keys</h3>
            <button type="button" class="gd-icon" x-on:click="helpOpen = false" aria-label="Close">×</button>
        </div>
        <div class="gd-keys">
            <section>
                <h4>Adding goods</h4>
                <dl>
                    <div><dt><kbd>F2</kbd></dt><dd>The entry box, from anywhere</dd></div>
                    <div><dt>Scan</dt><dd>Adds it; scanning it again adds one more. A carton's barcode adds the carton.</dd></div>
                    <div><dt><kbd>Enter</kbd></dt><dd>Adds what is typed — the exact code, else the highlighted match — and goes to its quantity</dd></div>
                    <div><dt><kbd>6</kbd><kbd>*</kbd></dt><dd>The next item scanned or picked comes in as 6 (6 cartons for a carton code)</dd></div>
                    <div><dt><kbd>+</kbd> <kbd>−</kbd></dt><dd>One more / one fewer of the row last worked on</dd></div>
                    <div><dt><kbd>↑</kbd> <kbd>PgUp</kbd></dt><dd>Up into the rows</dd></div>
                </dl>
            </section>
            <section>
                <h4>In the rows</h4>
                <dl>
                    <div><dt><kbd>Enter</kbd></dt><dd>Next cell Enter stops at (set them at the top), then back to the entry box. <kbd>Shift</kbd>+<kbd>Enter</kbd> goes back one.</dd></div>
                    <div><dt><kbd>←</kbd> <kbd>→</kbd> <kbd>Tab</kbd></dt><dd>Cell to cell</dd></div>
                    <div><dt><kbd>↑</kbd> <kbd>↓</kbd></dt><dd>Row to row, same column. <kbd>PgUp</kbd> <kbd>PgDn</kbd> ten rows; <kbd>Ctrl</kbd>+<kbd>Home</kbd>/<kbd>End</kbd> first and last.</dd></div>
                    <div><dt><kbd>+</kbd> <kbd>−</kbd></dt><dd>On a quantity: one more / one fewer</dd></div>
                    <div><dt><kbd>Esc</kbd></dt><dd>Puts back what the cell held; again, back to the entry box</dd></div>
                    <div><dt>A letter</dt><dd>On the product: search for another product for the row</dd></div>
                    <div><dt><kbd>Ctrl</kbd>+<kbd>Del</kbd></dt><dd>Removes the row — <kbd>Ctrl</kbd>+<kbd>Z</kbd> brings it back</dd></div>
                    <div><dt><kbd>F4</kbd></dt><dd>The row's details: expiry, serial numbers, its discounts</dd></div>
                    <div><dt><kbd>%</kbd></dt><dd>A discount on this row, straight into its amount</dd></div>
                    <div><dt><kbd>i</kbd></dt><dd>How the row's Cost Price is worked out</dd></div>
                </dl>
            </section>
            <section>
                <h4>The rest of the GRN</h4>
                <dl>
                    <div><dt><kbd>F3</kbd></dt><dd>Supplier</dd></div>
                    <div><dt><kbd>F6</kbd></dt><dd>Add a bill discount</dd></div>
                    <div><dt><kbd>F7</kbd></dt><dd>Add an expense (transport, loading…)</dd></div>
                    <div><dt>In a discount</dt><dd>Type the amount (<kbd>%</kbd> for a percentage), <kbd>Enter</kbd> to its description, <kbd>Enter</kbd> again for the next one; <kbd>Enter</kbd> on an empty one finishes. <kbd>Ctrl</kbd>+<kbd>Del</kbd> removes, <kbd>Alt</kbd>+<kbd>↑</kbd><kbd>↓</kbd> reorders.</dd></div>
                    <div><dt><kbd>F8</kbd></dt><dd>Payment: <kbd>←</kbd><kbd>→</kbd> choose the method, <kbd>Enter</kbd> through its details; in a split payment, <kbd>Enter</kbd> after the last adds the next while money is unallocated; then <kbd>Enter</kbd> on Save GRN</dd></div>
                    <div><dt><kbd>F9</kbd></dt><dd>Print barcode labels</dd></div>
                    <div><dt><kbd>Ctrl</kbd>+<kbd>S</kbd> <kbd>F10</kbd></dt><dd>Save the GRN</dd></div>
                    <div><dt>Locked price</dt><dd>Typing in it asks for an approval password</dd></div>
                </dl>
            </section>
        </div>
    </div>
</div>

{{-- Barcode labels (F9) ── --}}
<div class="gd-modal" x-show="showBarcodeModal" x-cloak x-on:click.self="closeLabels()" role="dialog" aria-modal="true" aria-labelledby="gd-labels-title">
    <div class="gd-dialog gd-dialog-wide">
        <div class="gd-dialog-head">
            <h3 id="gd-labels-title">Print barcode labels</h3>
            <button type="button" class="gd-icon" x-on:click="closeLabels()" aria-label="Close">×</button>
        </div>
        <div class="gd-labels-list">
            <table>
                <thead>
                    <tr>
                        <th scope="col"><input type="checkbox" :checked="allLabelsSelected()" x-on:change="toggleAllLabels()" aria-label="All products"></th>
                        <th scope="col">Product</th>
                        <th scope="col">SKU</th>
                        <th scope="col" class="gd-right">Qty</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="row in rows().filter(entry => entry.line.product_id)" :key="row.key">
                        <tr>
                            <td><input type="checkbox" :value="row.key" x-model="selectedBarcodes" :aria-label="productName(row.line)"></td>
                            <td x-text="productName(row.line)"></td>
                            <td x-text="product(row.line)?.sku || ''"></td>
                            <td class="gd-right" x-text="quantityText(row.line.quantity)"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="gd-labels-options">
            <label>Labels per product
                <select x-model="barcodeQuantityMode">
                    <option value="grn">One per unit received</option>
                    <option value="one">One per product</option>
                    <option value="fixed">A fixed number each</option>
                </select>
            </label>
            <label x-show="barcodeQuantityMode === 'fixed'">Copies each
                <input type="number" x-model="barcodeFixedCopies" min="1">
            </label>
            <label>Label size
                <select x-model="barcodeSize">
                    <option value="38x25">38 × 25 mm roll</option>
                    <option value="50x25">50 × 25 mm roll</option>
                    <option value="50x25_windows10">50 × 25 mm roll and windows 10</option>
                    <option value="60x40">60 × 40 mm roll</option>
                    <option value="100x50">100 × 50 mm roll</option>
                    <option value="zebra_gt800_3up">Zebra GT800 (3 per row)</option>
                    <option value="a4">A4 sheet (3 × 8)</option>
                </select>
            </label>
            <label class="gd-check"><input type="checkbox" x-model="barcodeShowPrice"> Price on the label</label>
        </div>
        <p class="gd-error" x-show="labelError" x-text="labelError" role="alert" x-cloak></p>
        <div class="gd-dialog-foot">
            <span x-text="selectedBarcodes.length ? selectedBarcodes.length + ' products · ' + calculateLabelCount() + ' labels' : 'No products ticked'"></span>
            <button type="button" class="gd-btn" x-on:click="closeLabels()">Cancel <kbd>Esc</kbd></button>
            <button type="button" class="gd-btn gd-btn-primary" x-ref="labelsPrint" x-on:click="printSelectedBarcodes()">Print <kbd>Enter</kbd></button>
        </div>
    </div>
</div>

{{-- A scanned product, or lines already here, that are not the chosen supplier's --}}
<div class="gd-modal" x-show="supplierPrompt" x-cloak role="alertdialog" aria-modal="true" aria-labelledby="gd-supplier-title">
    <div class="gd-dialog">
        <div class="gd-dialog-head">
            <h3 id="gd-supplier-title">Not from this supplier</h3>
            <button type="button" class="gd-icon" x-on:click="closeSupplierPrompt()" aria-label="Close">×</button>
        </div>
        <template x-for="message in supplierPrompt?.messages || []" :key="message">
            <p class="gd-dialog-text" x-text="message"></p>
        </template>
        <div class="gd-dialog-foot">
            <span></span>
            <button type="button" class="gd-btn" x-show="supplierPrompt?.keys.length" x-on:click="removeForeignRows()">Remove those items</button>
            <button type="button" class="gd-btn gd-btn-primary" x-ref="supplierPromptOk" x-on:click="closeSupplierPrompt()">OK <kbd>Esc</kbd></button>
        </div>
    </div>
</div>

{{-- Approval password for a locked price ── --}}
<div class="gd-modal" x-show="priceApprovalOpen" x-cloak role="dialog" aria-modal="true" aria-labelledby="gd-approval-title">
    <div class="gd-dialog">
        <div class="gd-dialog-head">
            <h3 id="gd-approval-title">Approval needed</h3>
            <button type="button" class="gd-icon" x-on:click="cancelPriceApproval()" aria-label="Cancel">×</button>
        </div>
        <p class="gd-dialog-text">Changing a cost or selling price needs an Administrator approval password. It unlocks every price on this GRN.</p>
        <template x-if="priceApprovalOpen">
            <input x-ref="priceApprovalInput" type="password" inputmode="numeric" autocomplete="new-password" data-scan-ignore
                maxlength="{{ \App\Services\ApprovalPasswords::MAX_LENGTH }}"
                x-model="priceApprovalCode" x-on:keydown.enter.prevent="submitPriceApproval()" :disabled="priceApprovalBusy"
                placeholder="Administrator password" aria-label="Administrator approval password" class="gd-password">
        </template>
        <p class="gd-error" x-show="priceApprovalError" x-text="priceApprovalError" role="alert"></p>
        <div class="gd-dialog-foot">
            <span></span>
            <button type="button" class="gd-btn" x-on:click="cancelPriceApproval()">Cancel <kbd>Esc</kbd></button>
            <button type="button" class="gd-btn gd-btn-primary" x-on:click="submitPriceApproval()" :disabled="priceApprovalBusy">
                <span x-text="priceApprovalBusy ? 'Checking…' : 'Approve'"></span> <kbd>Enter</kbd>
            </button>
        </div>
    </div>
</div>
