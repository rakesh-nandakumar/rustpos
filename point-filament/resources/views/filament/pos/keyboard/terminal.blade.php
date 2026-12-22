{{--
    Keyboard billing mode — the layout (see filament.pos.keyboard.script for
    the behaviour and the rules it follows).

    Rendered by the POS page in place of the touch layout while keyboardMode
    is on, inside the same posTerminal component: same cart, same totals,
    same checkout. Left: the bill as a spreadsheet, with an entry row under
    its last line where items are scanned or typed. Right: who and what the
    bill is for, its totals, and the payment panel that replaces the touch
    layout's checkout sheet.

    Every button here takes `x-on:mousedown.prevent`: a click works as
    usual, but the focus stays in the grid, so the next scan or keystroke
    still lands where it should.
--}}
<div
    :class="expanded ? 'fixed inset-0 z-40 h-full w-full rounded-none shadow-none' : 'h-[calc(100dvh-10.5rem)] min-h-[30rem] rounded-xl shadow-sm'"
    class="flex overflow-hidden border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900"
>
    {{-- ── Bill ──────────────────────────────────────────────────────────
         A spreadsheet: one row per line, and under the last one the entry
         row, where the next item is scanned or typed. The entry row is the
         first row of an empty bill and sticks to the bottom of a long one,
         so it is always in reach. Every cell is focusable; the one under the
         cursor (kbLineKey / kbField) is ringed, and a cell that takes a
         typed value is an open input the moment the cursor lands on it. --}}
    <section class="relative flex min-w-0 flex-1 flex-col border-e border-gray-200 dark:border-white/10" aria-label="Bill">
        {{-- What just happened, in one line — never a popup to dismiss. --}}
        <div class="flex shrink-0 items-center gap-2 border-b border-gray-200 px-3 py-1.5 dark:border-white/10">
            <div id="pos-kb-notice" class="min-h-5 min-w-0 flex-1 truncate text-sm" aria-live="polite">
                <template x-if="kbNotice">
                    <span :class="kbNoticeClass" class="font-medium" x-text="kbNotice.text"></span>
                </template>
                <template x-if="! kbNotice && kbMultiplierHint">
                    <span class="text-primary-600 dark:text-primary-400" x-text="kbMultiplierHint"></span>
                </template>
                <template x-if="! kbNotice && ! kbMultiplierHint">
                    <span class="text-gray-400 dark:text-gray-500" x-text="cart.length ? formatQty(cartCount) + ' item' + (cartCount === 1 ? '' : 's') + ' on this bill' : 'Ready — scan the first item'"></span>
                </template>
            </div>
            {{-- Same switch as the touch layout's: codes only, or names too. --}}
            <button
                type="button"
                x-on:mousedown.prevent
                x-on:click="barcodeOnly = ! barcodeOnly; kbRefreshResults()"
                :class="barcodeOnly
                    ? 'bg-primary-600 text-white ring-primary-600'
                    : 'bg-white text-gray-500 ring-gray-300 hover:text-gray-700 dark:bg-gray-800 dark:text-gray-400 dark:ring-white/10'"
                class="inline-flex h-7 shrink-0 items-center gap-1 rounded-md px-2.5 text-xs font-semibold ring-1 transition"
                :aria-pressed="barcodeOnly.toString()"
                :title="barcodeOnly ? 'Matching barcodes only — click to search names too' : 'Matching names and codes — click for barcodes only'"
            >
                <x-filament::icon icon="heroicon-m-qr-code" class="h-3.5 w-3.5" />
                <span x-text="barcodeOnly ? 'Codes only' : 'Names + codes'"></span>
            </button>
        </div>

        {{-- A return staged as Refund With Exchange (Alt+R) ── --}}
        @include('filament.pos.exchange-strip')

        {{-- Bill lines + the entry row ── --}}
        <div x-ref="cartList" class="min-h-0 flex-1 overflow-auto">
            <table class="w-full table-fixed border-collapse text-sm">
                <colgroup>
                    <col class="w-10">
                    <col>
                    <col class="w-28">
                    <col class="w-24">
                    <col class="w-28">
                    <col class="w-28">
                    <col class="w-32">
                </colgroup>
                <thead class="sticky top-0 z-20 bg-gray-100 dark:bg-gray-800">
                    <tr class="text-[11px] font-semibold tracking-wide text-gray-500 uppercase dark:text-gray-400">
                        <th class="px-2 py-2 text-center">#</th>
                        <template x-for="field in kbFields" :key="field">
                            <th
                                class="px-3 py-2"
                                :class="[
                                    field === 'item' || field === 'lot' ? 'text-start' : 'text-end',
                                    field === kbField && kbLineKey !== null ? 'text-primary-600 dark:text-primary-400' : '',
                                ]"
                                x-text="kbFieldLabels[field]"
                            ></th>
                        </template>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(line, i) in cart" :key="line.key">
                        <tr
                            :data-kb-line="line.key"
                            class="border-b border-gray-100 dark:border-white/5"
                            :class="line.key === kbLineKey
                                ? 'bg-primary-50 dark:bg-primary-500/10'
                                : (i % 2 ? 'bg-gray-50/60 dark:bg-white/[0.02]' : '')"
                        >
                            {{-- # ── --}}
                            <td class="relative px-2 py-2 text-center align-top text-xs tabular-nums text-gray-400" x-on:mousedown.prevent="kbClickCell(line, 'qty')">
                                <span x-show="line.key === kbLineKey" class="absolute inset-y-0 start-0 w-1 bg-primary-600"></span>
                                {{-- The line the quick keys act on from the entry row. --}}
                                <span x-show="kbLineKey === null && line.key === kbLastLineKey" class="absolute inset-y-0 start-0 w-1 bg-primary-300 dark:bg-primary-500/50"></span>
                                <span class="leading-7" x-text="i + 1"></span>
                            </td>

                            {{-- Item ── --}}
                            <td
                                tabindex="-1"
                                data-kb="grid-cell"
                                :data-kb-cell="line.key + ':item'"
                                class="px-3 py-2 align-top outline-none"
                                :class="kbCellClass(line, 'item')"
                                x-on:mousedown.prevent="kbClickCell(line, 'item')"
                                x-on:dblclick="kbDoubleClickCell(line, 'item')"
                            >
                                {{-- The product's picture, small, when it has one
                                     (kbLineImage()) — no taller than the two lines
                                     of text beside it, so the row keeps its height.
                                     One that fails to load stands aside. --}}
                                <div class="flex min-w-0 items-center gap-2">
                                    <template x-if="kbLineImage(line)">
                                        <img :src="kbLineImage(line)" alt="" loading="lazy" decoding="async" draggable="false" x-on:error="$el.remove()" class="h-8 w-8 shrink-0 rounded border border-gray-200 bg-white object-cover dark:border-white/10">
                                    </template>
                                    <div class="min-w-0 flex-1">
                                        {{-- An unlisted line's name is typed right here
                                             (kbIsTypedCell()): Enter goes on to its
                                             quantity, Ctrl+Enter opens its unit and
                                             categories. --}}
                                        {{-- It reaches over the Lot cell, which an
                                             unlisted line leaves empty, so a name has
                                             room to be typed on a narrow screen. --}}
                                        <template x-if="kbIsEditing(line, 'item')">
                                            <div class="relative mb-0.5 h-8">
                                                <input
                                                    data-kb="cell"
                                                    type="text"
                                                    autocomplete="off"
                                                    spellcheck="false"
                                                    maxlength="255"
                                                    x-model="kbEditValue"
                                                    x-on:mousedown.stop
                                                    x-on:blur="kbBlurEdit(line.key, 'item')"
                                                    :placeholder="kbEditPlaceholder('item')"
                                                    aria-label="Item name"
                                                    style="width: calc(100% + 7rem)"
                                                    class="absolute inset-y-0 start-0 z-10 rounded-md border border-primary-500 bg-white px-2 text-[0.95rem] font-medium text-gray-900 shadow-sm outline-none ring-2 ring-primary-500/30 dark:bg-gray-800 dark:text-gray-100"
                                                >
                                            </div>
                                        </template>
                                        <div class="flex items-center gap-1.5">
                                            <span x-show="! kbIsEditing(line, 'item')" class="truncate text-[0.95rem] font-medium text-gray-900 dark:text-gray-100" x-text="line.name"></span>
                                            <template x-if="line.bundle_id">
                                                <span class="shrink-0 rounded bg-primary-100 px-1 text-[10px] font-semibold text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">Combo</span>
                                            </template>
                                            <template x-if="line.gift_voucher_code">
                                                <span class="shrink-0 rounded bg-rose-100 px-1 text-[10px] font-semibold text-rose-700 dark:bg-rose-500/15 dark:text-rose-300" title="Issued when the bill is paid">Gift voucher</span>
                                            </template>
                                            <template x-if="line.deal">
                                                <span class="shrink-0 truncate rounded bg-amber-100 px-1 text-[10px] font-semibold text-amber-700 dark:bg-amber-500/15 dark:text-amber-400" x-text="line.deal.name"></span>
                                            </template>
                                        </div>
                                        <div class="flex items-center gap-2 text-[11px] text-gray-500 dark:text-gray-400">
                                            {{-- On this line, not beside the name: a narrow
                                                 Item column still shows the name. --}}
                                            <template x-if="line.is_unlisted && ! line.gift_voucher_code">
                                                <span class="shrink-0 rounded bg-amber-100 px-1 text-[10px] font-semibold text-amber-700 dark:bg-amber-500/15 dark:text-amber-400" x-text="unlistedTag(line)"></span>
                                            </template>
                                            <span class="truncate font-mono" x-show="line.code" x-text="line.code"></span>
                                            <template x-if="line.gift_voucher_code">
                                                <span class="truncate" x-text="giftTermsLabel(line) + ' · issued on payment'"></span>
                                            </template>
                                            <template x-if="line.is_unlisted && ! line.gift_voucher_code && unlistedCategoryLabel(line)">
                                                <span class="truncate" x-text="unlistedCategoryLabel(line)"></span>
                                            </template>
                                            <template x-if="requiresSerial(line)">
                                                <span
                                                    class="shrink-0 font-semibold"
                                                    :class="line.serial_ids.length === line.quantity ? 'text-green-700 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'"
                                                    x-text="'Serials ' + line.serial_ids.length + '/' + kbSerialsNeeded(line)"
                                                ></span>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </td>

                            {{-- Lot ── --}}
                            <td
                                tabindex="-1"
                                data-kb="grid-cell"
                                :data-kb-cell="line.key + ':lot'"
                                class="px-3 py-2 align-top text-xs outline-none"
                                :class="kbCellClass(line, 'lot')"
                                x-on:mousedown.prevent="kbClickCell(line, 'lot')"
                                x-on:dblclick="kbDoubleClickCell(line, 'lot')"
                            >
                                <template x-if="line.product_id && line.is_batch_tracked !== false && ! line.is_unlisted">
                                    <div class="leading-7" :title="hasLot(line) ? lotTitle(line) : 'No lot selected'">
                                        <span x-show="hasLot(line)" class="block truncate font-mono text-gray-700 dark:text-gray-300" x-text="lotNumber(line)"></span>
                                        <span x-show="! hasLot(line)" class="font-semibold text-amber-600 dark:text-amber-400">Choose lot</span>
                                    </div>
                                </template>
                                <template x-if="line.product_id && line.is_batch_tracked === false && ! line.is_unlisted">
                                    <span class="leading-7 text-gray-400">Unified</span>
                                </template>
                                <template x-if="! line.product_id">
                                    <span class="leading-7 text-gray-300 dark:text-gray-600">—</span>
                                </template>
                            </td>

                            {{-- Qty ── --}}
                            <td
                                tabindex="-1"
                                data-kb="grid-cell"
                                :data-kb-cell="line.key + ':qty'"
                                class="px-3 py-2 text-end align-top outline-none"
                                :class="kbCellClass(line, 'qty')"
                                x-on:mousedown.prevent="kbClickCell(line, 'qty')"
                            >
                                <template x-if="kbIsEditing(line, 'qty')">
                                    <input
                                        data-kb="cell"
                                        type="text"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        x-model="kbEditValue"
                                        x-on:mousedown.stop
                                        x-on:blur="kbBlurEdit(line.key, 'qty')"
                                        :placeholder="kbEditPlaceholder('qty')"
                                        aria-label="Quantity"
                                        class="h-8 w-full rounded-md border border-primary-500 bg-white px-2 text-end text-sm font-semibold tabular-nums text-gray-900 outline-none ring-2 ring-primary-500/30 dark:bg-gray-800 dark:text-gray-100"
                                    >
                                </template>
                                <template x-if="! kbIsEditing(line, 'qty')">
                                    <div class="leading-7">
                                        <span class="text-base font-semibold tabular-nums text-gray-900 dark:text-gray-100" x-text="formatQty(line.quantity)"></span>
                                        <span x-show="line.base_unit" class="ms-0.5 text-[10px] text-gray-500 dark:text-gray-400" x-text="line.base_unit?.code || line.base_unit?.name"></span>
                                    </div>
                                </template>
                            </td>

                            {{-- Price — protected: Enter twice (or a double-click) opens it.
                                 An unlisted line's price is typed straight in. ── --}}
                            <td
                                tabindex="-1"
                                data-kb="grid-cell"
                                :data-kb-cell="line.key + ':price'"
                                class="px-3 py-2 text-end align-top outline-none"
                                :class="kbCellClass(line, 'price')"
                                x-on:mousedown.prevent="kbClickCell(line, 'price')"
                                x-on:dblclick="kbDoubleClickCell(line, 'price')"
                            >
                                <template x-if="kbIsEditing(line, 'price')">
                                    <input
                                        data-kb="cell"
                                        type="text"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        x-model="kbEditValue"
                                        x-on:mousedown.stop
                                        x-on:blur="kbBlurEdit(line.key, 'price')"
                                        :placeholder="kbEditPlaceholder('price')"
                                        aria-label="Unit price"
                                        class="h-8 w-full rounded-md border bg-white px-2 text-end text-sm font-semibold tabular-nums text-gray-900 outline-none ring-2 dark:bg-gray-800 dark:text-gray-100"
                                        :class="line.is_unlisted ? 'border-primary-500 ring-primary-500/30' : 'border-amber-500 ring-amber-500/30'"
                                    >
                                </template>
                                <template x-if="! kbIsEditing(line, 'price')">
                                    <div class="leading-7 tabular-nums">
                                        <span x-show="unlistedNeedsPrice(line)" class="text-xs font-semibold text-amber-600 dark:text-amber-400">Type price</span>
                                        <span x-show="! unlistedNeedsPrice(line)" class="text-gray-800 dark:text-gray-200" x-text="(Number(line.price) || 0).toFixed(2)"></span>
                                        <span x-show="line.price_override" class="ms-0.5 text-[10px] font-semibold text-amber-600 dark:text-amber-400" title="Price changed at the till">edited</span>
                                        <span
                                            x-show="kbPriceArmed?.key === line.key"
                                            class="block text-[10px] leading-3 font-semibold text-amber-600 dark:text-amber-400"
                                        >Enter again</span>
                                    </div>
                                </template>
                            </td>

                            {{-- Discount ── --}}
                            <td
                                tabindex="-1"
                                data-kb="grid-cell"
                                :data-kb-cell="line.key + ':discount'"
                                class="px-3 py-2 text-end align-top outline-none"
                                :class="kbCellClass(line, 'discount')"
                                x-on:mousedown.prevent="kbClickCell(line, 'discount')"
                            >
                                <template x-if="kbIsEditing(line, 'discount')">
                                    <input
                                        data-kb="cell"
                                        type="text"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        x-model="kbEditValue"
                                        x-on:mousedown.stop
                                        x-on:blur="kbBlurEdit(line.key, 'discount')"
                                        :placeholder="kbEditPlaceholder('discount')"
                                        aria-label="Line discount — a percentage like 10%, or an amount off each unit"
                                        class="h-8 w-full rounded-md border border-primary-500 bg-white px-2 text-end text-sm font-semibold tabular-nums text-gray-900 outline-none ring-2 ring-primary-500/30 dark:bg-gray-800 dark:text-gray-100"
                                    >
                                </template>
                                <template x-if="! kbIsEditing(line, 'discount')">
                                    <div class="leading-7 tabular-nums">
                                        {{-- A discount set before the price (an unlisted
                                             code's default) shows as its rate until
                                             there is an amount for it to come to. --}}
                                        <template x-if="lineDiscount(line) > 0 || lineDealDiscount(line) > 0 || (line.discount_type && Number(line.discount_value) > 0)">
                                            <span>
                                                <span class="font-semibold text-green-700 dark:text-green-400" x-text="'-' + (lineDiscount(line) + lineDealDiscount(line)).toFixed(2)"></span>
                                                <span
                                                    x-show="line.discount_type && Number(line.discount_value) > 0"
                                                    class="block text-[10px] leading-3 text-gray-500 dark:text-gray-400"
                                                    x-text="line.discount_type === 'percentage' ? Number(line.discount_value) + '%' : (Number(line.discount_value) || 0).toFixed(2) + ' / unit'"
                                                ></span>
                                            </span>
                                        </template>
                                        <template x-if="! (lineDiscount(line) > 0 || lineDealDiscount(line) > 0 || (line.discount_type && Number(line.discount_value) > 0))">
                                            <span class="text-gray-300 dark:text-gray-600">—</span>
                                        </template>
                                    </div>
                                </template>
                            </td>

                            {{-- Total ── --}}
                            <td
                                tabindex="-1"
                                data-kb="grid-cell"
                                :data-kb-cell="line.key + ':total'"
                                class="px-3 py-2 text-end align-top outline-none"
                                :class="kbCellClass(line, 'total')"
                                x-on:mousedown.prevent="kbClickCell(line, 'total')"
                            >
                                <template x-if="kbIsEditing(line, 'total')">
                                    <input
                                        data-kb="cell"
                                        type="text"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        x-model="kbEditValue"
                                        x-on:mousedown.stop
                                        x-on:blur="kbBlurEdit(line.key, 'total')"
                                        :placeholder="kbEditPlaceholder('total')"
                                        aria-label="Line total — sets the quantity"
                                        class="h-8 w-full rounded-md border border-primary-500 bg-white px-2 text-end text-sm font-semibold tabular-nums text-gray-900 outline-none ring-2 ring-primary-500/30 dark:bg-gray-800 dark:text-gray-100"
                                    >
                                </template>
                                <template x-if="! kbIsEditing(line, 'total')">
                                    <div class="leading-7 tabular-nums">
                                        <span class="text-base font-bold text-gray-900 dark:text-gray-100" x-text="lineNet(line).toFixed(2)"></span>
                                        <span
                                            x-show="lineDiscount(line) > 0 || lineDealDiscount(line) > 0"
                                            class="block text-[10px] leading-3 text-gray-400 line-through"
                                            x-text="lineGross(line).toFixed(2)"
                                        ></span>
                                    </div>
                                </template>
                            </td>
                        </tr>
                    </template>

                    {{-- The entry row: scan or type here. Its quantity cell is
                         how many of the next item (blank = 1). Sticky at the
                         bottom, so it never scrolls away on a long bill. --}}
                    <tr data-kb-entry>
                        <td class="sticky bottom-0 z-10 border-t-2 border-primary-500/60 bg-white px-2 py-2 text-center dark:bg-gray-900">
                            <x-filament::icon icon="heroicon-m-plus" class="mx-auto h-4 w-4 text-primary-500" />
                        </td>
                        <td colspan="2" class="sticky bottom-0 z-10 border-t-2 border-primary-500/60 bg-white px-2 py-2 dark:bg-gray-900">
                            <div class="relative">
                                <x-filament::icon icon="heroicon-m-qr-code" class="pointer-events-none absolute inset-y-0 start-2.5 my-auto h-5 w-5 text-gray-400" />
                                <input
                                    data-kb="search"
                                    data-scan-ignore
                                    type="text"
                                    autocomplete="off"
                                    autocapitalize="off"
                                    spellcheck="false"
                                    x-model="search"
                                    x-on:input="kbOnSearchInput()"
                                    x-on:focus="kbOnEntryFocus('item')"
                                    :placeholder="barcodeOnly ? 'Scan or type a barcode…' : 'Scan, or type a code or product name…'"
                                    aria-label="Next item — barcode, code or product name"
                                    aria-describedby="pos-kb-notice"
                                    class="h-10 w-full rounded-md border bg-white ps-10 pe-3 text-base font-medium text-gray-900 outline-none dark:bg-gray-800 dark:text-gray-100"
                                    :class="kbLineKey === null && kbField === 'item'
                                        ? 'border-primary-500 ring-2 ring-primary-500/30'
                                        : 'border-gray-300 dark:border-white/10'"
                                >
                            </div>
                        </td>
                        <td class="sticky bottom-0 z-10 border-t-2 border-primary-500/60 bg-white px-2 py-2 dark:bg-gray-900">
                            <input
                                data-kb="entry-qty"
                                type="text"
                                inputmode="decimal"
                                autocomplete="off"
                                x-model="kbEntryQty"
                                x-on:focus="kbOnEntryFocus('qty')"
                                placeholder="1"
                                aria-label="How many of the next item"
                                class="h-10 w-full rounded-md border bg-white px-2 text-end text-base font-semibold tabular-nums text-gray-900 outline-none placeholder:text-gray-300 dark:bg-gray-800 dark:text-gray-100 dark:placeholder:text-gray-600"
                                :class="kbLineKey === null && kbField === 'qty'
                                    ? 'border-primary-500 ring-2 ring-primary-500/30'
                                    : 'border-gray-300 dark:border-white/10'"
                            >
                        </td>
                        <td colspan="3" class="sticky bottom-0 z-10 border-t-2 border-primary-500/60 bg-white px-3 py-2 text-end text-xs text-gray-400 dark:bg-gray-900 dark:text-gray-500">
                            <span x-show="! cart.length">Scan an item, or type a code or name and press Enter.</span>
                            <span x-show="cart.length">↑ to change a line · Space or Num Enter twice to pay</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        {{-- Product search: hangs off the entry row (kbPlaceResults()) ── --}}
        <div
            x-show="kbResultsVisible"
            x-cloak
            class="fixed z-50 flex flex-col overflow-hidden rounded-lg border border-gray-200 bg-white shadow-xl dark:border-white/10 dark:bg-gray-900"
            :style="kbResultsStyle"
            role="listbox"
            aria-label="Matching products"
        >
            <div data-kb="results-list" class="min-h-0 flex-1 overflow-y-auto">
                <template x-for="(r, i) in kbResultList" :key="r.id">
                    <button
                        type="button"
                        role="option"
                        :data-kb-result-index="i"
                        :aria-selected="(i + kbResultOffset === kbResultIndex).toString()"
                        x-on:mousedown.prevent
                        x-on:click="kbClickResult(i + kbResultOffset)"
                        x-on:mouseenter="kbResultIndex = i + kbResultOffset"
                        class="flex w-full items-center gap-3 border-b border-gray-100 px-3 py-2 text-start last:border-b-0 dark:border-white/5"
                        :class="i + kbResultOffset === kbResultIndex ? 'bg-primary-50 dark:bg-primary-500/10' : ''"
                    >
                        <span class="min-w-0 flex-1">
                            <span class="flex items-center gap-1.5">
                                <span class="truncate font-medium text-gray-900 dark:text-gray-100" x-text="kbResultName(r)"></span>
                                <template x-if="r.type === 'product' && r.product.deal">
                                    <span class="shrink-0 rounded bg-amber-100 px-1 text-[10px] font-semibold text-amber-700 dark:bg-amber-500/15 dark:text-amber-400">Deal</span>
                                </template>
                            </span>
                            <span class="block truncate font-mono text-xs text-gray-500 dark:text-gray-400" x-text="kbResultCode(r)"></span>
                        </span>
                        <span class="shrink-0 text-end">
                            <span class="block text-sm font-semibold tabular-nums text-gray-900 dark:text-gray-100" x-text="kbResultPrice(r)"></span>
                            <span
                                class="block text-xs"
                                :class="r.type === 'product' && Number(r.product.quantity) <= 0 ? 'font-semibold text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-gray-400'"
                                x-text="kbResultStock(r)"
                            ></span>
                        </span>
                    </button>
                </template>
            </div>
            <div class="flex shrink-0 items-center gap-3 bg-gray-50 px-3 py-1.5 text-[11px] text-gray-500 dark:bg-white/5 dark:text-gray-400">
                <span><kbd class="font-sans font-semibold">↑ ↓</kbd> choose</span>
                <span><kbd class="font-sans font-semibold">Enter</kbd> add</span>
                <span><kbd class="font-sans font-semibold">Esc</kbd> clear</span>
            </div>
        </div>

        <div
            x-show="kbCostTarget && kbCostTarget.product_id && ! kbCostTarget.is_unlisted && ! kbCostTarget.bundle_id"
            class="flex h-8 shrink-0 min-w-0 items-center gap-2 border-t border-gray-200 bg-amber-50/70 px-3 text-[11px] dark:border-white/10 dark:bg-amber-400/[0.06]"
            aria-live="polite"
        >
            <span class="min-w-0 flex-1 truncate font-medium text-gray-600 dark:text-gray-300" x-text="kbCostTarget?.name"></span>
            <span
                class="inline-flex shrink-0 items-center gap-1.5 rounded-md border px-2 py-0.5 font-semibold"
                :class="kbStockEmpty(kbCostTarget)
                    ? 'border-red-300 bg-red-50 text-red-700 dark:border-red-400/30 dark:bg-red-400/10 dark:text-red-300'
                    : 'border-gray-300 bg-white text-gray-700 dark:border-white/15 dark:bg-white/5 dark:text-gray-200'"
                title="Everything in stock, all batches added up"
            >
                <span>Total stock</span>
                <span class="tabular-nums" x-text="kbStockLabel(kbCostTarget)"></span>
            </span>
            <span
                x-show="kbLastPriceLabel(kbCostTarget)"
                class="inline-flex shrink-0 items-center gap-1.5 rounded-md border border-sky-300 bg-sky-100 px-2 py-0.5 font-semibold text-sky-800 dark:border-sky-400/30 dark:bg-sky-400/10 dark:text-sky-300"
                title="The lowest price the till lets this go for without approval"
            >
                <span>Last price</span>
                <span class="tabular-nums" x-text="kbLastPriceLabel(kbCostTarget)"></span>
            </span>
            <span class="inline-flex shrink-0 items-center gap-1.5 rounded-md border border-amber-300 bg-amber-100 px-2 py-0.5 font-semibold text-amber-800 dark:border-amber-400/30 dark:bg-amber-400/10 dark:text-amber-300">
                <span>Cost price</span>
                <span class="tabular-nums" x-text="kbCostLabel(kbCostTarget)"></span>
            </span>
        </div>

        {{-- Keys for what is on screen right now ── --}}
        <div class="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-1 border-t border-gray-200 bg-gray-50 px-3 py-1.5 text-[11px] text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
            <template x-for="hint in kbHints" :key="hint[0] + hint[1]">
                <span class="inline-flex items-center gap-1 whitespace-nowrap">
                    <kbd class="rounded border border-gray-300 bg-white px-1 font-sans text-[10px] font-semibold text-gray-700 dark:border-white/15 dark:bg-gray-800 dark:text-gray-200" x-text="hint[0]"></kbd>
                    <span x-text="hint[1]"></span>
                </span>
            </template>
        </div>
    </section>

    {{-- ── Summary & payment ───────────────────────────────────────────── --}}
    <aside class="flex w-96 shrink-0 flex-col bg-gray-50/60 dark:bg-gray-950/30" aria-label="Bill summary and payment">
        {{-- Header: who we are, and this till's switches ── --}}
        <div class="shrink-0 border-b border-gray-200 bg-white px-3 py-2 dark:border-white/10 dark:bg-gray-900">
            <div class="flex flex-wrap items-center gap-1.5">
                <div class="min-w-0 flex-1 truncate text-sm font-bold text-gray-800 dark:text-gray-100" x-text="businessName || 'POS'"></div>

                <div class="fi-pos-action-slot">
                <button
                    type="button"
                    x-on:mousedown.prevent
                    x-on:click="kbToggleAutoPrint()"
                    :aria-pressed="kbAutoPrint.toString()"
                    aria-label="Toggle automatic receipt printing"
                    style="--fi-pos-action-expanded: 8rem; --fi-pos-action-label-width: 5rem"
                    class="fi-pos-action rounded-lg border transition-colors"
                    :class="kbAutoPrint
                        ? 'border-primary-500 bg-primary-500/10 text-primary-600 dark:border-primary-400/40 dark:text-primary-400'
                        : 'border-gray-300 text-gray-400 hover:bg-gray-100 dark:border-white/10 dark:hover:bg-white/10'"
                >
                    <span class="fi-pos-action-label text-xs font-semibold" x-text="kbAutoPrint ? 'Auto print on' : 'Auto print off'"></span>
                    <x-filament::icon icon="heroicon-m-printer" class="h-5 w-5" />
                </button>
                </div>
                <div class="fi-pos-action-slot">
                <button
                    type="button"
                    x-on:mousedown.prevent
                    x-on:click="kbToggleSound()"
                    :aria-pressed="kbSound.toString()"
                    aria-label="Toggle scan error sound"
                    style="--fi-pos-action-expanded: 9rem; --fi-pos-action-label-width: 6rem"
                    class="fi-pos-action rounded-lg border border-gray-300 text-gray-400 transition-colors hover:bg-gray-100 dark:border-white/10 dark:hover:bg-white/10"
                >
                    <span class="fi-pos-action-label text-xs font-semibold" x-text="kbSound ? 'Mute scan sound' : 'Enable scan sound'"></span>
                    <x-filament::icon x-show="kbSound" icon="heroicon-m-speaker-wave" class="h-5 w-5" />
                    <x-filament::icon x-show="! kbSound" icon="heroicon-m-speaker-x-mark" class="h-5 w-5" />
                </button>
                </div>
                <template x-if="customerDisplayEnabled">
                    <div class="fi-pos-action-slot">
                    <button
                        type="button"
                        x-on:mousedown.prevent
                        x-on:click="toggleCustomerDisplay()"
                        :aria-label="displayConnected ? 'Close customer display' : 'Open customer display'"
                        style="--fi-pos-action-expanded: 10rem; --fi-pos-action-label-width: 7rem"
                        class="fi-pos-action relative rounded-lg border transition-colors"
                        :class="displayConnected
                            ? 'border-emerald-500 bg-emerald-500/10 text-emerald-600 dark:border-emerald-400/40 dark:text-emerald-400'
                            : 'border-gray-300 text-gray-400 hover:bg-gray-100 dark:border-white/10 dark:hover:bg-white/10'"
                    >
                        <span class="fi-pos-action-label text-xs font-semibold">Customer display</span>
                        <x-filament::icon icon="heroicon-m-tv" class="h-5 w-5" />
                        <span x-show="displayConnected" class="absolute -top-1 -end-1 h-2 w-2 rounded-full bg-emerald-500 ring-2 ring-white dark:ring-gray-900"></span>
                    </button>
                    </div>
                </template>
                <div class="fi-pos-action-slot">
                <button
                    type="button"
                    x-on:mousedown.prevent
                    x-on:click="toggleExpanded()"
                    :aria-label="expanded ? 'Exit fullscreen' : 'Enter fullscreen'"
                    style="--fi-pos-action-expanded: 9rem; --fi-pos-action-label-width: 6rem"
                    class="fi-pos-action rounded-lg border border-gray-300 text-gray-400 transition-colors hover:bg-gray-100 dark:border-white/10 dark:hover:bg-white/10"
                >
                    <span class="fi-pos-action-label text-xs font-semibold" x-text="expanded ? 'Exit fullscreen' : 'Enter fullscreen'"></span>
                    <x-filament::icon x-show="! expanded" icon="heroicon-m-arrows-pointing-out" class="h-5 w-5" />
                    <x-filament::icon x-show="expanded" icon="heroicon-m-arrows-pointing-in" class="h-5 w-5" />
                </button>
                </div>
                <div class="fi-pos-action-slot">
                <button
                    type="button"
                    x-on:mousedown.prevent
                    x-on:click="toggleKeyboardMode()"
                    aria-label="Switch to touchscreen layout"
                    aria-keyshortcuts="Control+Alt+K"
                    style="--fi-pos-action-expanded: 9rem; --fi-pos-action-label-width: 6rem"
                    class="fi-pos-action rounded-lg border border-gray-300 text-gray-600 transition-colors hover:bg-gray-100 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/10"
                >
                    <span class="fi-pos-action-label text-xs font-semibold">Touch layout</span>
                    <x-filament::icon icon="heroicon-m-device-tablet" class="h-5 w-5" />
                </button>
                </div>
            </div>

            {{-- Branch · till · drawer ── --}}
            <div class="mt-1.5 flex items-center gap-2 text-xs">
                <x-filament::icon icon="heroicon-m-building-library" class="h-3.5 w-3.5 shrink-0 text-gray-400" />
                <template x-if="! activeSession && branches.length > 1">
                    <select
                        class="fi-input h-7 min-w-0 flex-1 rounded-md border-gray-300 py-0 text-xs dark:bg-gray-800"
                        :value="selectedBranchId ?? ''"
                        x-on:change="switchBranch($event.target.value)"
                        aria-label="Branch"
                    >
                        <option value="" x-text="selectedBranchId ? branches.find(b => b.id === selectedBranchId)?.name ?? 'Branch' : 'Select branch…'"></option>
                        <template x-for="branch in branches" :key="branch.id">
                            <option :value="branch.id" x-text="branch.name"></option>
                        </template>
                    </select>
                </template>
                <template x-if="activeSession || branches.length <= 1">
                    <span class="min-w-0 truncate font-medium text-gray-700 dark:text-gray-200" x-text="activeSession?.branch_name ?? branches.find(b => b.id === selectedBranchId)?.name ?? 'No branch assigned'"></span>
                </template>
                <span class="text-gray-300 dark:text-gray-600">·</span>
                <x-filament::icon icon="heroicon-m-banknotes" class="h-3.5 w-3.5 shrink-0 text-gray-400" />
                <template x-if="activeSession">
                    <span class="min-w-0 truncate font-medium text-gray-700 dark:text-gray-200" x-text="activeSession.till_name"></span>
                </template>
                <template x-if="! activeSession && tills.length > 1">
                    <select
                        class="fi-input h-7 min-w-0 flex-1 rounded-md border-gray-300 py-0 text-xs dark:bg-gray-800"
                        :value="selectedTillId ?? ''"
                        x-on:change="tillId = Number($event.target.value) || null; assignTill()"
                        aria-label="Till"
                    >
                        <option value="">Select till…</option>
                        <template x-for="till in tills" :key="till.id">
                            <option :value="till.id" x-text="till.name"></option>
                        </template>
                    </select>
                </template>
                <template x-if="! activeSession && tills.length === 1">
                    <span class="truncate font-medium text-gray-700 dark:text-gray-200" x-text="tills[0].name"></span>
                </template>
                <template x-if="! activeSession && tills.length === 0">
                    <a :href="tillsUrl" class="truncate font-medium text-primary-600 hover:underline dark:text-primary-400">Create a till</a>
                </template>
                {{-- The drawer's cash: only with pos.view_till_cash (TillCash). --}}
                <template x-if="activeSession && canSeeTillCash">
                    <a :href="cashMovementsUrl" class="ms-auto shrink-0 text-primary-600 hover:underline dark:text-primary-400" title="Cash expected in the drawer">
                        <span class="tabular-nums" x-text="money(activeSession.expected_cash)"></span>
                    </a>
                </template>
            </div>

            {{-- Till & bill tools (all reachable with Tab, too) ── --}}
            <div class="mt-1.5 flex flex-wrap gap-1">
                <button
                    type="button"
                    x-on:mousedown.prevent
                    x-on:click="kbOpenHeld()"
                    class="flex items-center gap-1 rounded border px-2 py-1 text-xs font-medium transition-colors"
                    :class="heldSales.length > 0
                        ? 'border-amber-500 bg-amber-100 text-amber-700 hover:bg-amber-200 dark:border-amber-400 dark:bg-amber-500/20 dark:text-amber-300'
                        : 'border-gray-300 text-gray-500 hover:bg-gray-100 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/10'"
                >
                    <x-filament::icon icon="heroicon-m-pause-circle" class="h-3.5 w-3.5" />
                    Held
                    <span x-show="heldSales.length > 0" class="rounded-full bg-amber-500 px-1.5 text-[10px] font-bold text-white" x-text="heldSales.length"></span>
                    <kbd class="font-sans text-[10px] opacity-60">F5</kbd>
                </button>
                <template x-if="canCreateReturns">
                    <button type="button" x-on:mousedown.prevent x-on:click="kbOpenReturn()" class="flex items-center gap-1 rounded border border-gray-300 px-2 py-1 text-xs font-medium text-gray-500 hover:bg-gray-100 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/10">
                        <x-filament::icon icon="heroicon-m-arrow-uturn-left" class="h-3.5 w-3.5" />
                        Return
                        <kbd class="font-sans text-[10px] opacity-60">Alt+R</kbd>
                    </button>
                </template>
                <template x-if="activeSession && canWithdrawCash">
                    <div class="contents">
                        <button type="button" x-on:mousedown.prevent x-on:click="openWithdraw()" class="flex items-center gap-1 rounded border border-gray-300 px-2 py-1 text-xs font-medium text-gray-500 hover:bg-gray-100 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/10">
                            <x-filament::icon icon="heroicon-m-arrow-path" class="h-3.5 w-3.5" />
                            Cash
                        </button>
                        <button type="button" x-on:mousedown.prevent x-on:click="openCloseTill()" class="flex items-center gap-1 rounded border border-gray-300 px-2 py-1 text-xs font-medium text-gray-500 hover:bg-gray-100 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/10">
                            <x-filament::icon icon="heroicon-m-lock-closed" class="h-3.5 w-3.5" />
                            Close till
                        </button>
                        <button type="button" x-on:mousedown.prevent x-on:click="printTaReport()" x-show="isTaUser && isTaEnabled" x-cloak class="flex items-center gap-1 rounded border border-gray-300 px-2 py-1 text-xs font-medium text-gray-500 hover:bg-gray-100 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/10">
                            <x-filament::icon icon="heroicon-m-printer" class="h-3.5 w-3.5" />
                            Print Day Report
                        </button>
                    </div>
                </template>
                @if (auth()->user()?->hasPermissionTo('pos.stock_withdrawal') && auth()->user()?->hasPermissionTo('pos_stock_withdrawals.access'))
                    <a
                        href="{{ \App\Filament\Resources\StockWithdrawalResource::getUrl('index') }}"
                        class="flex items-center gap-1 rounded border border-gray-300 px-2 py-1 text-xs font-medium text-gray-500 hover:bg-gray-100 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/10"
                    >
                        <x-filament::icon icon="heroicon-m-archive-box-arrow-down" class="h-3.5 w-3.5" />
                        Stock withdrawal
                    </a>
                @endif
            </div>
        </div>

        {{-- Sales rung up here that have not reached the server yet. --}}
        <div class="flex shrink-0 justify-center">
            @include('filament.partials.pos-outbox-badge', ['block' => true])
        </div>

        {{-- Same notices as the touch layout ── --}}
        <template x-if="offlineProblem">
            <div class="shrink-0 border-b border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                <div class="font-semibold">Offline sales</div>
                <div class="mt-0.5" x-text="offlineProblem"></div>
            </div>
        </template>
        <template x-if="syncIssue">
            <div class="shrink-0 border-b border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">
                <div class="font-semibold">A sale is waiting for a manager's review</div>
                <div class="mt-0.5">
                    <span class="font-mono" x-text="syncIssue.reference"></span>:
                    <span x-text="syncIssue.message"></span>
                </div>
                <button type="button" class="mt-1 underline" x-on:mousedown.prevent x-on:click="syncIssue = null">Dismiss</button>
            </div>
        </template>
        <template x-if="amending">
            <div class="shrink-0 border-b border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                Correction in progress: the original invoice is voided. Edit this bill and complete it to create its replacement.
            </div>
        </template>

        {{-- Customer ── --}}
        <template x-if="! walkinOnly">
            <div class="shrink-0 border-b border-gray-200 px-3 py-2 dark:border-white/10">
                <div class="flex items-center gap-2">
                    <x-filament::icon icon="heroicon-m-user" class="h-4 w-4 shrink-0 text-gray-400" />
                    <button
                        type="button"
                        x-on:mousedown.prevent
                        x-on:click="kbOpenCustomer()"
                        class="min-w-0 flex-1 truncate text-start text-sm font-semibold text-gray-800 hover:text-primary-600 dark:text-gray-100 dark:hover:text-primary-400"
                        x-text="selectedCustomer?.business_name ?? 'Walk-in customer'"
                    ></button>
                    <kbd class="rounded border border-gray-300 px-1 font-sans text-[10px] font-semibold text-gray-500 dark:border-white/15 dark:text-gray-400">Alt+C</kbd>
                    <button
                        type="button"
                        x-on:mousedown.prevent
                        x-on:click="$dispatch('open-quick-customer')"
                        class="flex h-6 w-6 shrink-0 items-center justify-center rounded-md border border-primary-500 bg-primary-50 text-primary-600 transition hover:bg-primary-100 dark:border-primary-400/50 dark:bg-primary-500/10 dark:text-primary-400"
                        title="Add a new customer"
                    >
                        <x-filament::icon icon="heroicon-m-plus" class="h-3.5 w-3.5" />
                    </button>
                </div>
                <template x-if="customerId && (loyaltyProgram || creditBalance > 0)">
                    <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
                        <template x-if="customerContextData.loyalty_tier">
                            <span class="rounded-full bg-primary-100 px-2 py-0.5 font-semibold text-primary-700 dark:bg-primary-500/20 dark:text-primary-300" x-text="customerContextData.loyalty_tier"></span>
                        </template>
                        <template x-if="loyaltyProgram">
                            <span x-text="loyaltyBalance.toLocaleString() + ' pts'"></span>
                        </template>
                        <template x-if="creditBalance > 0">
                            <span x-text="money(creditBalance) + ' store credit'"></span>
                        </template>
                    </div>
                </template>
            </div>
        </template>

        {{-- Who is making the sale (the payment panel has its own list) ── --}}
        @if ($employeeCommissionEnabled)
            <div x-show="! checkoutOpen" class="shrink-0">
                @include('filament.pos.bill-employees', ['touch' => false])
            </div>
        @endif

        {{-- Totals ── --}}
        <div class="shrink-0 space-y-1 border-b border-gray-200 px-3 py-2.5 text-sm dark:border-white/10">
            <div x-show="! checkoutOpen" class="space-y-1">
                <div class="flex justify-between text-gray-500 dark:text-gray-400">
                    <span x-text="formatQty(cartCount) + ' item' + (cartCount === 1 ? '' : 's') + ' · ' + cart.length + ' line' + (cart.length === 1 ? '' : 's')"></span>
                </div>
                <div class="flex justify-between">
                    <span class="text-gray-500 dark:text-gray-400">Subtotal</span>
                    <span class="font-medium tabular-nums" x-text="money(grossSubtotal)"></span>
                </div>
                <template x-if="lineDiscountTotal > 0">
                    <div class="flex justify-between text-green-700 dark:text-green-400">
                        <span>Line discounts</span>
                        <span class="tabular-nums" x-text="'-' + money(lineDiscountTotal)"></span>
                    </div>
                </template>
                <template x-if="dealDiscountTotal > 0">
                    <div class="flex justify-between text-amber-600 dark:text-amber-400">
                        <span>Deal discounts</span>
                        <span class="tabular-nums" x-text="'-' + money(dealDiscountTotal)"></span>
                    </div>
                </template>
                <template x-if="cartRuleDiscount > 0">
                    <div class="flex justify-between gap-2 text-sky-600 dark:text-sky-400">
                        <span class="truncate" x-text="'Spend & save · ' + (cartRule?.name ?? '')"></span>
                        <span class="tabular-nums" x-text="'-' + money(cartRuleDiscount)"></span>
                    </div>
                </template>
                <template x-if="canCartDiscount">
                    <div class="flex justify-between" :class="invoiceDiscountAmount > 0 ? 'text-green-700 dark:text-green-400' : 'text-gray-400 dark:text-gray-500'">
                        <button type="button" x-on:mousedown.prevent x-on:click="kbOpenDiscount()" class="flex items-center gap-1 hover:underline">
                            <span x-text="invoiceDiscountAmount > 0 ? 'Bill discount' + (discountType === 'percentage' ? ' (' + discountValue + '%)' : '') : 'Bill discount'"></span>
                            <kbd class="rounded border border-gray-300 px-1 font-sans text-[10px] font-semibold text-gray-500 dark:border-white/15 dark:text-gray-400">F9</kbd>
                        </button>
                        <span class="tabular-nums" x-text="invoiceDiscountAmount > 0 ? '-' + money(invoiceDiscountAmount) : '—'"></span>
                    </div>
                </template>
                @include('filament.pos.discount-approval-status')
                <div class="flex justify-between text-gray-500 dark:text-gray-400" x-show="vatEnabled">
                    <span>VAT</span>
                    <span class="tabular-nums" x-text="money(vatTotal)"></span>
                </div>
                <template x-if="quotation">
                    <div class="rounded bg-sky-50 px-2 py-0.5 text-xs text-sky-800 dark:bg-sky-500/10 dark:text-sky-300"
                        x-text="'Quotation ' + quotation.number + ' · quoted prices · may sell below stock'"></div>
                </template>
            </div>
            <div class="flex items-baseline justify-between gap-2 pt-1" :class="checkoutOpen ? '' : 'border-t border-gray-200 dark:border-white/10'">
                <span class="text-sm font-bold tracking-wide text-gray-500 uppercase dark:text-gray-400">Total</span>
                <span class="text-3xl font-bold whitespace-nowrap tabular-nums text-primary-600 dark:text-primary-400" x-text="money(netTotal)"></span>
            </div>
            <template x-if="exchange && ! checkoutOpen">
                <div class="space-y-0.5">
                    <div class="flex justify-between text-amber-700 dark:text-amber-400">
                        <span>Return amount (exchange)</span>
                        <span class="tabular-nums" x-text="'-' + money(exchangeCredit)"></span>
                    </div>
                    <div class="flex items-baseline justify-between">
                        <span class="font-bold text-gray-700 dark:text-gray-200" x-text="exchangeDueLabel"></span>
                        <span class="text-xl font-bold tabular-nums" :class="exchangeDueClass" x-text="exchangeDueText"></span>
                    </div>
                </div>
            </template>
        </div>

        {{-- ── The return just taken (Alt+R) ── --}}
        @include('filament.pos.keyboard.return-complete')

        {{-- ── Payment (Space) ── --}}
        <div x-show="checkoutOpen" x-cloak class="flex min-h-0 flex-1 flex-col">
            @include('filament.pos.keyboard.payment')
        </div>

        {{-- ── Ready / last sale ── --}}
        <div x-show="! checkoutOpen" class="flex min-h-0 flex-1 flex-col">
            <div class="min-h-0 flex-1 space-y-2 overflow-y-auto p-3">
                <template x-if="errors.length > 0">
                    <ul class="space-y-0.5 rounded-lg bg-red-50 p-3 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300">
                        <template x-for="error in errors" :key="error"><li x-text="error"></li></template>
                    </ul>
                </template>

                {{-- The sale just completed: the change to hand back, big, and
                     the receipt one key away. Stays until the next item is
                     scanned (or Esc) — nothing to click to "close". --}}
                <template x-if="saleCompleteOpen && lastReceipt">
                    <div class="overflow-hidden rounded-xl border-2 border-green-600 bg-green-50 dark:border-green-500/60 dark:bg-green-500/10">
                        <div class="flex items-center gap-2 bg-green-700 px-3 py-2 text-white">
                            <x-filament::icon icon="heroicon-m-check-circle" class="h-5 w-5 shrink-0" />
                            <span class="font-semibold" x-text="lastReceipt?.recalled ? 'Last bill' : 'Sale complete'">Sale complete</span>
                            <span class="ms-auto truncate font-mono text-xs opacity-90" x-text="kbSaleReference()"></span>
                        </div>
                        <div class="space-y-1 p-3 text-sm">
                            <template x-if="kbLastSale && kbLastSale.cashBack > 0">
                                <div class="mb-2 rounded-lg bg-white p-2 text-center dark:bg-gray-900">
                                    <div class="text-xs font-black text-red-700 uppercase dark:text-red-400">Cash to give back</div>
                                    <div class="text-4xl leading-tight font-black tabular-nums text-red-700 dark:text-red-400" x-text="'-' + money(kbLastSale.cashBack)"></div>
                                </div>
                            </template>
                            <template x-if="kbLastSale && kbLastSale.change > 0">
                                <div class="mb-2 rounded-lg bg-white p-2 text-center dark:bg-gray-900">
                                    <div class="text-[11px] font-black tracking-widest text-green-700 uppercase dark:text-green-400">Change to return</div>
                                    <div class="text-4xl leading-tight font-black tabular-nums text-green-700 dark:text-green-400" x-text="money(kbLastSale.change)"></div>
                                </div>
                            </template>
                            <template x-if="kbLastSale">
                                <div class="space-y-0.5">
                                    <template x-if="kbLastSale.exchange">
                                        <div class="flex justify-between text-amber-700 dark:text-amber-400"><span x-text="'Exchange · ' + kbLastSale.exchange.invoice_number"></span><span class="tabular-nums" x-text="'-' + money(kbLastSale.exchange.amount)"></span></div>
                                    </template>
                                    <div class="flex justify-between"><span class="text-gray-600 dark:text-gray-300" x-text="kbLastSale.exchange ? 'Payable' : 'Total'">Total</span><span class="font-semibold tabular-nums" x-text="money(kbLastSale.total)"></span></div>
                                    <div class="flex justify-between"><span class="text-gray-600 dark:text-gray-300" x-text="'Paid' + (kbLastSale.methods ? ' · ' + kbLastSale.methods : '')"></span><span class="tabular-nums" x-text="money(kbLastSale.tendered)"></span></div>
                                    <template x-if="kbLastSale.balance > 0">
                                        <div class="flex justify-between text-amber-700 dark:text-amber-400"><span>Left on account</span><span class="tabular-nums" x-text="money(kbLastSale.balance)"></span></div>
                                    </template>
                                    <template x-if="kbLastSale.customer">
                                        <div class="truncate text-xs text-gray-500 dark:text-gray-400" x-text="kbLastSale.customer"></div>
                                    </template>
                                </div>
                            </template>
                            <p
                                x-show="lastReceipt?.local"
                                class="text-xs"
                                :class="{
                                    'text-gray-500 dark:text-gray-400': lastReceipt?.sync === 'sending',
                                    'text-amber-600 dark:text-amber-400': lastReceipt?.sync === 'waiting',
                                    'text-green-700 dark:text-green-400': lastReceipt?.sync === 'synced',
                                    'text-red-600 dark:text-red-400': lastReceipt?.sync === 'review',
                                }"
                                x-text="saleSyncText()"
                            ></p>
                            <template x-if="lastReceipt?.can_print">
                                <div class="flex gap-2 pt-1">
                                    <button
                                        type="button"
                                        x-on:mousedown.prevent
                                        x-on:click="kbPrintReceipt()"
                                        :disabled="receiptLoading"
                                        class="flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-white py-2 text-sm font-semibold text-green-800 ring-1 ring-green-600 hover:bg-green-100 disabled:opacity-50 dark:bg-gray-900 dark:text-green-300"
                                    >
                                        <x-filament::icon icon="heroicon-m-printer" class="h-4 w-4" />
                                        Receipt
                                        <kbd class="font-sans text-[10px] opacity-60">Shift</kbd>
                                    </button>
                                    <button
                                        type="button"
                                        x-on:mousedown.prevent
                                        x-on:click="kbPrintInvoiceA4()"
                                        :disabled="! lastReceipt?.invoice_id"
                                        :title="lastReceipt?.invoice_id ? 'Print the A4 invoice' : 'The A4 invoice is ready once the sale reaches the server'"
                                        class="flex shrink-0 items-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-100 disabled:opacity-40 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/15"
                                    >
                                        A4
                                        <kbd class="font-sans text-[10px] opacity-60">Alt+Shift</kbd>
                                    </button>
                                </div>
                            </template>
                            {{-- The two ways back into a sale, while it is
                                 still the sale on the screen: its money alone,
                                 or the whole thing. --}}
                            <div class="flex gap-2" x-show="lastReceipt?.invoice_id">
                                <button
                                    type="button"
                                    x-on:mousedown.prevent
                                    x-on:click="kbEditPayment()"
                                    class="flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-white py-2 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-100 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/15"
                                >
                                    <x-filament::icon icon="heroicon-m-banknotes" class="h-4 w-4" />
                                    Payment
                                    <kbd class="font-sans text-[10px] opacity-60">F10</kbd>
                                </button>
                                <button
                                    type="button"
                                    x-show="canEditLastSale"
                                    x-on:mousedown.prevent
                                    x-on:click="kbEditSale()"
                                    :disabled="amendLoading"
                                    class="flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-white py-2 text-sm font-semibold text-red-700 ring-1 ring-red-300 hover:bg-red-50 disabled:opacity-50 dark:bg-gray-900 dark:text-red-300 dark:ring-red-500/30"
                                >
                                    <x-filament::icon icon="heroicon-m-pencil-square" class="h-4 w-4" />
                                    Edit sale
                                    <kbd class="font-sans text-[10px] opacity-60">Tab</kbd>
                                </button>
                            </div>
                            @if ($employeeCommissionEnabled)
                                <button
                                    type="button"
                                    x-show="lastReceipt?.invoice_id"
                                    x-on:mousedown.prevent
                                    x-on:click="kbEditEmployees()"
                                    title="Change who made this sale"
                                    class="flex w-full items-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-100 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/15"
                                >
                                    <x-filament::icon icon="heroicon-m-user-group" class="h-4 w-4 shrink-0" />
                                    <span class="shrink-0">Edit employee</span>
                                    <span class="min-w-0 flex-1 truncate text-end text-xs font-normal text-gray-500 dark:text-gray-400" x-text="kbLastSale?.employees ?? ''"></span>
                                    <kbd class="shrink-0 font-sans text-[10px] opacity-60">Alt+E</kbd>
                                </button>
                            @endif
                            @if ($canMarkAsTa)
                                <label
                                    x-show="! lastReceipt?.is_ta_invoice"
                                    x-cloak
                                    class="flex cursor-pointer items-center gap-2 rounded-md border border-gray-200 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900"
                                >
                                    <input
                                        type="checkbox"
                                        :checked="Boolean(lastReceipt?.is_ta_invoice ?? markAsTa)"
                                        x-on:change="kbSetSaleTaStatus($event.target.checked)"
                                        :disabled="! lastReceipt?.invoice_id || taStatusSaving"
                                        :title="lastReceipt?.invoice_id ? 'Add this bill to Archived Invoices' : 'Available after this sale syncs to the server'"
                                        class="h-4 w-4 accent-green-700"
                                    >
                                    <span class="font-medium text-gray-700 dark:text-gray-300">Mark as Arc</span>
                                    <span x-show="taStatusSaving" class="ms-auto text-xs text-gray-500 dark:text-gray-400">Saving…</span>
                                    <span x-show="! lastReceipt?.invoice_id" class="ms-auto text-xs text-gray-500 dark:text-gray-400">Available after sync</span>
                                </label>
                            @endif
                            <p class="pt-1 text-center text-xs text-gray-500 dark:text-gray-400">Scan the next item to start a new bill.</p>
                        </div>
                    </div>
                </template>

                {{-- The one before, once the next bill has started. --}}
                <template x-if="! saleCompleteOpen && lastReceipt && kbLastSale">
                    <div class="flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-2 text-xs text-gray-500 dark:border-white/10 dark:bg-gray-900 dark:text-gray-400">
                        <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0 text-green-600" />
                        <span class="min-w-0 flex-1 truncate">
                            Last sale <span class="font-mono" x-text="kbSaleReference()"></span> · <span class="tabular-nums" x-text="money(kbLastSale.total)"></span> <kbd class="font-sans text-[10px] opacity-60">F2</kbd>
                        </span>
                        <template x-if="lastReceipt?.can_print">
                            <button type="button" x-on:mousedown.prevent x-on:click="kbPrintReceipt()" class="shrink-0 font-semibold text-primary-600 hover:underline dark:text-primary-400">Reprint</button>
                        </template>
                    </div>
                </template>

                <template x-if="cartHasIncompleteTracking">
                    <p class="text-xs font-medium text-amber-600 dark:text-amber-400">Some items need serial numbers — select the line and press Enter on its Item field.</p>
                </template>
            </div>

            <div class="shrink-0 space-y-2 border-t border-gray-200 p-3 dark:border-white/10">
                <template x-if="canCheckout && cart.length > 0">
                    <button
                        type="button"
                        x-on:mousedown.prevent
                        x-on:click="kbOpenPay()"
                        :disabled="cart.length === 0"
                        class="flex w-full items-center justify-center gap-2 rounded-lg bg-green-700 py-3.5 text-base font-semibold text-white hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        <span x-text="exchangeShort ? money(exchangeUncovered) + ' still to buy' : 'Pay ' + money(exchange ? Math.max(0, expectedInvoiceTotal - exchangeCredit) : netTotal)"></span>
                        <kbd class="rounded bg-white/20 px-1.5 font-sans text-xs">Space · Num Enter ×2</kbd>
                    </button>
                </template>
                <div class="grid gap-1.5" :class="giftVouchersEnabled ? 'grid-cols-4' : 'grid-cols-3'">
                    <button
                        type="button"
                        x-on:mousedown.prevent
                        x-on:click="kbHold()"
                        :disabled="cart.length === 0 || holding"
                        class="flex flex-col items-center rounded-lg border border-gray-300 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-100 disabled:opacity-40 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/10"
                    >
                        Hold <kbd class="font-sans text-[10px] font-normal opacity-60">F4</kbd>
                    </button>
                    {{-- Amber, like the touch layout's button and the bill's
                         "Unlisted" tag: the one way to sell what is not in the
                         catalogue yet, so it should not pass for a grey tool. --}}
                    <button
                        type="button"
                        x-on:mousedown.prevent
                        x-on:click="kbOpenUnlisted()"
                        :disabled="! unlistedEnabled"
                        :title="unlistedEnabled ? 'Sell something that is not in the system yet — no stock is recorded' : 'Unlisted items are switched off for this business'"
                        :class="unlistedEnabled
                            ? 'border-dashed border-amber-400/70 bg-amber-50/60 text-amber-700 hover:bg-amber-100 dark:border-amber-400/30 dark:bg-amber-400/5 dark:text-amber-400 dark:hover:bg-amber-400/10'
                            : 'border-gray-300 text-gray-700 dark:border-white/10 dark:text-gray-300'"
                        class="flex flex-col items-center rounded-lg border py-1.5 text-xs font-semibold disabled:opacity-40"
                    >
                        Unlisted item <kbd class="font-sans text-[10px] font-normal opacity-60">Ins</kbd>
                    </button>
                    {{-- Sell a printed gift voucher (kbOpenGiftVoucher()). --}}
                    <template x-if="giftVouchersEnabled">
                        <button
                            type="button"
                            x-on:mousedown.prevent
                            x-on:click="kbOpenGiftVoucher()"
                            title="Sell a gift voucher: its number, then its details to confirm"
                            class="flex flex-col items-center rounded-lg border border-rose-300/70 bg-rose-50/60 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100 dark:border-rose-400/30 dark:bg-rose-400/5 dark:text-rose-300 dark:hover:bg-rose-400/10"
                        >
                            Gift voucher <kbd class="font-sans text-[10px] font-normal opacity-60">Alt+G</kbd>
                        </button>
                    </template>
                    <button
                        type="button"
                        x-on:mousedown.prevent
                        x-on:click="kbCancelBill()"
                        :disabled="cart.length === 0"
                        class="flex flex-col items-center rounded-lg border border-gray-300 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-100 disabled:opacity-40 dark:border-white/10 dark:text-gray-300 dark:hover:bg-white/10"
                    >
                        Clear bill <kbd class="font-sans text-[10px] font-normal opacity-60">F6</kbd>
                    </button>
                </div>
            </div>
        </div>
    </aside>
</div>
