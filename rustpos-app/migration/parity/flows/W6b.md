# Flow list: W6b POS browser side (terminal JavaScript, offline till, customer display, till print views)

Status: draft

Paths are relative to `point-filament/`. This JavaScript is to be **kept** and run in the new app with `$wire` replaced by a compatibility layer, so the first five tables are the contract with the server.

Short names:
**P** = `resources/views/filament/pages/pos.blade.php`,
**KS** = `resources/views/filament/pos/keyboard/script.blade.php`,
**KO** = `resources/views/filament/pos/keyboard/overlays.blade.php`,
**KT** = `resources/views/filament/pos/keyboard/terminal.blade.php`,
**OB** = `resources/views/filament/partials/pos-outbox-script.blade.php`,
**BG** = `resources/views/filament/partials/pos-outbox-badge.blade.php`,
**CS** = `resources/views/filament/pos/catalog-store.blade.php`,
**CM** = `resources/views/filament/pos/catalog-methods.blade.php`,
**DL** = `resources/views/filament/pos/discount-limit-methods.blade.php`,
**DM** = `resources/views/filament/pos/deal-methods.blade.php`,
**RM** = `resources/views/filament/pos/return-methods.blade.php`,
**XC** = `resources/views/filament/pos/exchange-cover-methods.blade.php`,
**HD** = `resources/views/filament/pos/held-delete-methods.blade.php`,
**VE** = `resources/views/filament/pos/voucher-encash.blade.php`,
**MK** = `resources/views/filament/pos/modal-keys.blade.php`,
**CD** = `resources/views/pos/customer-display.blade.php`,
**SW** = `public/sw.js`,
**PG** = `app/Filament/Pages/Pos.php`,
**VD** = `resources/views/filament/partials/draft-storage-script.blade.php`,
**VS** = `resources/views/filament/partials/scan-capture-script.blade.php`,
**VC** = `resources/views/filament/partials/catalog-search-script.blade.php`,
**VU** = `resources/views/filament/partials/unlisted-item-script.blade.php`,
**PW** = `resources/views/filament/partials/pwa-script.blade.php`,
**QC** = `resources/views/livewire/quick-customer-create.blade.php`.

## Contents

Contract tables: T1 `$wire` calls, T2 data injected by Blade/PHP, T3 events, T4 HTTP requests, T5 browser storage and channels.
Flows: W6b-01 page boot and catalogue, 02 live updates, 03 finding and adding items, 04 lines, lots, serials, price change, 05 unlisted items and gift vouchers, 06 totals and discounts, 07 discount limits and approvals, 08 customer, credit, loyalty, voucher, 09 payments and splits, 10 complete sale (server path), 11 instant sale and offline queue, 12 queue replay and outbox screen, 13 hold, resume, clear, draft, 14 after the sale, 15 returns and exchange, 16 till open/close, cash, reports, 17 voucher cash-out, 18 keyboard shortcuts, 19 barcode scanner routing, 20 customer display, 21 service worker, 22 print views.

---

## T0 What the compatibility layer must provide

- No `$wire.$set`, `$wire.entangle`, `wire:model` or `wire:click` exists in these files. The only forms are `$wire.method(...)` (returns a Promise), one `$wire.upload(...)` and one `$wire.call(...)` (`P:10793`). The only `wire:` attribute is `wire:ignore` on the terminal root (`P:38`), plus two embedded Livewire components `<livewire:quick-customer-create>` (`P:12312`, `P:12313`), which are **not** JavaScript and need a replacement that emits the same events (T3).
- The script is registered inside Livewire's `@script` block (`P:4503`, `P:12311`) as `Alpine.data('posTerminal', ...)` (`P:4686`), wrapped by `withPosKeyboard` from the keyboard script (`P:4681`). The other `*-methods` files are object fragments spliced into that component (`P:4971`, `P:4979`-`4981`, `P:10251`-`10256`).
- Globals the script needs from outside: `window.VellixCatalog` (`VC:27`), `VellixDraft` (`VD:48`), `VellixOutbox` (`OB:78`), `VellixPosCatalog` (`CS:26`), `VellixScan` (`VS:152`), `VellixUnlisted` (`VU:38`), and **Filament's `FilamentNotification`** (title/body/success|info|warning|danger/send), used throughout (e.g. `P:7105`).
- Expected failure behaviour: a rejected promise is treated as "no connection"; a business refusal is a resolved object `{ok:false, errors:[...]}` or `{ok:false, message}`. Keep that split.

## T1 `$wire` calls

Returns list the fields the browser actually reads.

| # | Call and arguments | Source | How the result is used |
|---|---|---|---|
| 1 | `amendSale(pendingAmendmentId)` | `P:5389` | Boot, when `amending` and cart empty. `{ok,errors,payload}` -> `hydrateCart(payload)`, draft saved |
| 2 | `amendSale(lastReceipt.invoice_id)` | `P:10325` | "Edit sale". Same shape; on ok `amending=true`, last receipt dropped |
| 3 | `productLots(product.id, selectedBranchId)` | `P:7058`, `P:8905` | Array of groups, each `{lots:[{id, sale_price, available_quantity, internal_batch_number, expiry_date, cost_price, limit_price, max_discount, is_new, is_fefo_front, sell_order}]}` (`P:8805`-`8840`) |
| 4 | `createBatch({product_id, quantity, sale_price, notes, price_approval_password?})` | `P:7408` | `{ok,errors,batch:{id,sale_price,limit_price,available_quantity,internal_batch_number,expiry_date}}` |
| 5 | `verifyQuickProductApproval(code)` | `P:7518`, `P:7557` | `{ok,errors}`. Method is declared twice (`P:7505`, `P:7544`); the second wins |
| 6 | `createProduct({name, department_id, department_name, main_category_id, main_category_name, sub_category_id, sub_category_name, unit_id, quantity, sale_price, vat_rate, notes, barcode, sku})` | `P:7638` | `{ok,errors,product:{id,name,sku,barcode,is_batch_tracked,vat_rate,main_category_id,main_category,sub_category,base_unit}, batch}`; pushed to catalogue and added to cart (`P:7670`-`7702`) |
| 7 | `lookupBarcode(code, this.branchId ?? null)` | `P:7806` | `{product}` (catalogue-row shape) or null; exceptions swallowed |
| 8 | `resolveScan(code, selectedBranchId)` | `P:7839` | `{ok,message,product_id,product_name,quantity,serial_ids,lot}` (`P:7889`-`7945`) |
| 9 | `checkGiftVoucher(code)` | `P:8220` | `{ok,errors,code,terms:{balance_based,value,discount_type,maximum_discount,minimum_purchase,valid_until}}` (`P:8229`, `P:8178`) |
| 10 | `availableSerials(product_id, selectedBranchId, batch_id\|null)` | `P:9011` | Array of serials, cached per product id |
| 11 | `selectBranch(branchId)` | `P:9096` | `{ok,errors}`; on ok full page reload |
| 12 | `assignTill(tillId)` | `P:9120` | `{ok,branch_id,till_id,previous_closing_balance,previous_closing_hidden,steady_cash_float,session,receipt_numbers}`; not ok or other branch -> reload (`P:9127`) |
| 13 | `revealOpeningBalance(password, tillId)` | `P:9226` | `{ok,errors,previous_closing_balance}` |
| 14 | `revealCloseReconciliation(password)` | `P:9227` | `{ok,errors,reconciliation}` |
| 15 | `startSession(amount, note, reason, tillId, overrideOpeningBalance, approvalPassword)` | `P:9304` | `{ok,errors,session,receipt_numbers}`; `session` has `id, till_id, till_name, expected_cash` |
| 16 | `sessionReconciliation()` | `P:9375`, `P:9794` | `{ok,reconciliation:{expected_balance,...}}` |
| 17 | `closeSession(countedCash\|null, note, reason, approvalPassword)` | `P:9468` | `{ok,errors,previous_closing_balance,previous_closing_hidden,steady_cash_float,receipt:{html}}`. Error text is pattern-matched (`P:9488`) |
| 18 | `verifyDayReportApproval(code)` | `P:9532` | `{ok,errors}` |
| 19 | `printTaReport()` | `P:9554` | `{ok,errors,html}`; html printed in a hidden iframe |
| 20 | `verifyCashOutApproval(code)` | `P:9658` | `{ok,errors}` |
| 21 | `verifyStockWithdrawalApproval(code)` | `P:9723` | `{ok,errors}`; on ok navigate to stock withdrawals |
| 22 | `createCashMovement({type:'in'\|'out', amount, reason_id, note})` | `P:9771` | `{ok,errors,expected_balance,receipt_html}` |
| 23 | `salePayment(invoiceId)` | `P:9920` | `{ok,errors,invoice_id,can_edit,reason,net_total,change,has_customer,payments:[{method,amount,reference,card_machine_id}],methods:[{code,requires_reference,...}],card_machines}` |
| 24 | `updateSalePayment(invoiceId, {payments:[{method,amount,reference,card_machine_id}]})` | `P:10011` | `{ok,errors,change,balance,tendered,methods_label,receipt,reconciliation}` |
| 25 | `saleEmployees(id)` | `P:10144` | `{ok,errors,invoice_id,employees:[{id,name}]}` |
| 26 | `updateSaleEmployees(invoiceId, [ids])` | `P:10215` | `{ok,errors,invoice_number,employees,receipt}` |
| 27 | `customerContext(Number(id))` | `P:10475` | Object: `credit_notes[{id,amount}]`, `credit_balance`, `loyalty_program{redemption_rate,minimum_points_to_redeem}`, `loyalty_balance`, `loyalty_tier`, `lifetime_points`, `till_credit{allowed,available,limit}` (`P:6773`-`6821`, `P:6920`) |
| 28 | `previewVoucher(code, customerId\|null, selectedBranchId, netSubtotal+vatTotal)` | `P:10583` | `{ok,message,name,discount,rule:{type,value,balance,minimum,maximum,single_use}}` |
| 29 | `verifyVoucherIssueApproval(code)` | `P:10714` | `{ok,errors,approver}` |
| 30 | `issueVoucher({voucher_type_id, discount_type, value, maximum_discount, minimum_purchase, usage_limit, valid_until, code, notes}, customerId\|null, netSubtotal+vatTotal)` | `P:10751` | `{ok,errors,approval_required,code,name,discount,rule}` |
| 31 | `upload('paymentAttachment', file, done, error)` then `call('uploadPaymentAttachment')` | `P:10793`, `P:10794` | `{ok,path}`; path stored in the custom field. Needs a replacement upload endpoint (property `PG:144`, method `PG:2552`) |
| 32 | `completeCheckout(payload, saleId, expectedInvoiceTotal)` | `P:11007` | `{ok,errors,reason,needs_code,prices,reconciliation,receipt,invoice_number,loyalty:{earned,balance}}`. `reason` in `price_changed`, `discount_limit`, `exchange_cash_back`, `price_change_approval` (`P:11021`-`11048`) |
| 33 | `receiptDocument(invoiceId, paper)` paper `thermal80`/`a4` | `P:11465`, `P:11993`, `KS:3964` | `{ok,html}` |
| 34 | `setSaleTaStatus(invoiceId, bool)` | `P:11857`, `KS:3804` | `{ok,errors,is_ta_invoice,expected_cash,pos_session_id}` |
| 35 | `recentBills(search\|null, limit 1 or 30)` | `P:11900`, `P:11957` | `{ok,message,bills:[{id,invoice_number,codes,can_print,at,this_shift,items,customer,total,tendered,change,balance}]}` |
| 36 | `holdSale({items, customer_id, discount_type, discount_value, ..., exchange?, quotation_id?})` | `P:12260` | `{ok,errors,held_sale}` |
| 37 | `resumeSale(heldSaleId)` | `P:12302` | `{ok,payload:{header,items}}` -> `hydrateCart`; no error handling |
| 38 | `discardHeldSale(id)` / `discardHeldSale(id, code)` | `HD:23`, `HD:69` | `{ok,errors}` |
| 39 | `authorizeDiscount(code, {items, discount, customer_id, ...})` | `DL:366` | `{ok,message,hint,approver}` (payload `DL:330`-`348`) |
| 40 | `verifyPosPriceChangeApproval(code)` | `DL:233` | `{ok,errors}` |
| 41 | `verifyExchangeCashBack(code)` | `XC:133` | `{ok,errors,approver}` |
| 42 | `verifyReturnApproval(code)` | `RM:45` | `{ok,errors}` |
| 43 | `returnProducts(query)` | `RM:317` | Array `{id,name,scan_code,barcode,sku}` (`RM:449`) |
| 44 | `returnCustomers(query)` | `RM:318` | Array `{id,business_name,phone}` |
| 45 | `returnSearch({basis,product_id,customer_id,from,until})` | `RM:368` | `{ok,errors,invoices:[{id,code,...}]}`; one result is opened at once (`RM:384`) |
| 46 | `returnLookup(code)` | `RM:416` | `{ok,errors,sale:{invoice_id,has_customer,refundable,lines[{invoice_item_id,quantity,returnable,paid_total,unit_price}],refunds[{code,name}]},reasons[{code,requires_note,triggers_damage}]}` |
| 47 | `nameSaleCustomer(invoice_id, customerId)` | `RM:645` | Same shape as `returnLookup` |
| 48 | `quoteExchange(request)` | `RM:738` | `{ok,errors,exchange}`; request shape `RM:714`-`725` |
| 49 | `createReturn({request_key,invoice_id,lines,refund_method,card_machine_id,reason_code,note,add_back_to_stock,in_return_box,stock_reason})` | `RM:773` | `{ok,errors,return_number,refund_amount,refund_method,credit_note,sale,reconciliation,stock_quantities[{product_id,quantity}],print_url:{thermal80,a4}}` |
| 50 | `verifyVoucherEncashApproval(code)` | `VE:92` | `{ok,errors,approver}` |
| 51 | `lookupVoucherForEncash(code)` | `VE:119` | `{ok,errors,found,...quote: face_value,commission,payout,commission_label}` |
| 52 | `encashVoucher({code,voucher_type_id,face_value,holder_name,note})` | `VE:151` | `{ok,errors,approval_required,encashment:{id,...},expected_balance}` |
| 53 | `voucherEncashmentSlip(id)` | `VE:180` | `{ok,html}` |

## T2 Data injected by Blade / PHP

### Component config (`posTerminal({...})`). Server values come from `PG` view data

| Property (same name unless noted) | Source | What it is (`PG` line) |
|---|---|---|
| `products`, `packagingProducts` | `P:40` | Start empty; filled by catalogue load |
| `catalogKey` | `P:42` | `t{tenant}.b{branch}` or null (`PG:368`) |
| `bundles`, `customers`, `employees` | `P:43`-`45` | bundles `{id,name,sku,sale_price}`; customers `{id,business_name,phone}` (`PG:373`) |
| `employeeCommissionEnabled`, `canSeeTillCash`, `normalTillCashOnly` | `P:46`-`48` | booleans (`PG:380`, `PG:385`, `PG:364`) |
| `heldSales`, `tills`, `selectedTillId` | `P:49`-`51` | (`PG:487`, `PG:353`, `PG:354`) |
| `openingBalance`, `previousClosingBalance`, `previousClosingHidden`, `steadyCashFloat`, `tillCashBehindPassword` | `P:52`-`56` | (`PG:355`-`363`) |
| `activeSession`, `branches`, `selectedBranchId`, `branchRequired` | `P:57`-`60` | (`PG:349`-`352`) |
| `cashMovementReasons`, `tillVarianceReasons` | `P:61`, `P:62` | reasons have `requires_note` (`PG:460`, `PG:465`) |
| `serverPaymentMethods` (from `$paymentMethods`) | `P:63` | `{code,name,requires_reference,requires_cheque_fields,is_custom,fields[{key,required}]}` (`PG:470`-`480`) |
| `serverCardMachines` | `P:64` | `{id,name,is_ta_machine}` (`PG:486`) |
| `canCartDiscount`, `canLineDiscount`, `discountLimitsEnabled`, `canVoucher` | `P:65`-`68` | permissions `pos.cart_discount`, `pos.line_discount`, `pos.voucher` (`PG:393`-`400`) |
| `voucherIssueMode`, `voucherTypes`, `voucherEncashMode`, `encashableVoucherTypes` | `P:69`-`72` | mode null or `password`/direct; types only when mode set (`PG:404`-`415`) |
| `canRedeemLoyalty`, `canCheckout`, `canEditUnitPrice`, `canWithdrawCash`, `canCreateReturns`, `canOverrideBatch`, `allowAmend` | `P:73`-`79` | (`PG:416`-`452`) |
| `tenantAllowNegativeStock` (from `$allowNegativeStock`), `lineAmountChangesQuantity`, `walkinOnly` | `P:81`-`83` | (`PG:453`, `PG:454`, `PG:488`) |
| `loyaltyEnabled`, `vouchersEnabled`, `giftVouchersEnabled`, `creditSalesEnabled`, `unlistedEnabled` | `P:84`-`88` | (`PG:492`-`501`) |
| `unlistedCodes`, `unitOptions`, `departmentOptions`, `categoryOptions`, `cartRules` | `P:92`-`96` | cart rules `{name,min_cart_value,discount_type,discount_value,max_discount_amount}` (`PG:506`-`526`). The script also defines a getter `departmentOptions` (`P:6432`) |
| `vatEnabled`, `businessName`, `labelPrefix`, `currencySymbol` | `P:97`-`100` | label prefix is `BarcodeLabel::CODE_PREFIX` (`PG:530`-`544`) |
| `customerDisplayEnabled`, `customerDisplayNumpad`, `customerDisplayUrl` | `P:101`-`103` | (`PG:552`-`554`) |
| `defaultLayout`, `defaultLayoutChangedAt`, `cashReceivedConfirmationRequired` | `P:104`-`106` | (`PG:561`-`570`) |
| `cashMovementsUrl`, `tillsUrl`, `draftKey` | `P:107`-`109` | draft key `vellix.draft.pos.cart.t{t}.u{u}.b{b}` (`PG:576`, `app/Support/DraftKey.php:24`) |
| `amending`, `pendingAmendmentId` | `P:110`, `P:111` | session `pos_amended_from_invoice_id` (`PG:577`) |
| `canMarkAsTa`, `markAsTa` (= `$canMarkAsTa`) | `P:112`, `P:113` | (`PG:456`) |
| `hasApprovalPasswordAccess`, `approvalNeeded` | `P:115`, `P:116` | `approvalNeeded` keys used: `pos_return`, `pos_price_change`, `pos_quick_product`, `pos_till_management`, `pos_cash_out`, `pos_stock_withdrawal`, `pos_held_sale_delete`, `pos_exchange_cash_back` (`PG:428`) |
| `departments`, `departmentMapping`, `unlistedCategoryTree` | `P:117`-`119` | mapping main_category_id -> department name (`PG:371`, `PG:372`) |
| `cashierName`, `receiptLetterhead`, `receiptNumbers`, `resumeHeldSaleId`, `isTaUser`, `isTaEnabled` | `P:120`-`125` | (`PG:584`-`590`, `PG:388`) |

### Other embedded values

| Value | Source |
|---|---|
| Catalogue bootstrap `{key: catalogKey, branch: selectedBranchId, url: route('pos.updates'), start: $updates ?? {}}` | `CS:301`-`304` |
| Cancelled-cart URL `route('pos.cancelled-cart')` | `P:12226` |
| Stock-withdrawal index URL (string-interpolated into JS) | `P:9693`, `P:9736` |
| Approval input `maxlength` = `ApprovalPasswords::MAX_LENGTH` | `P:1986`, `VE:231` |
| `@if ($employeeCommissionEnabled)` blocks; `$canMarkAsTa` block | `P:811`, `P:2692`, `P:3139`, `P:3696`, `P:3719`, `KT:765`, `KT:955`, `KT:970` |
| `@if ($checkoutKeypad)`: on-screen cash keypad and `data-pad` attribute | `P:3143`, `P:3357`, `P:3363`, `P:3481` |
| Keypad key lists via `@foreach` | `P:3388`, `P:4438` |
| Stock-withdrawal button needs two permissions (server-side `@if`) | `KT:685` |
| Outbox: barcode patterns `InvoiceBarcode::PATTERNS` | `OB:91` |
| Outbox `CFG`: `owner` (`DraftKey::outbox()` = `vellix.draft.pos.outbox.t{t}.u{u}`), `tenant`, `user`, `syncUrl`, `css` (provisional receipt CSS), `invoiceNote`, `invoiceTemplate` (`default`/`template2`/`template3`), `employeeCommissionEnabled`, `showDiscountDetails` | `OB:69`-`133` |
| Customer display `CFG`: `numpad`, `media`, `currency` | `CD:440`-`442`, `routes/web.php:288` |
| Service worker URL `asset('sw.js')` | `PW:23` |

## T3 Browser events (no Livewire `Livewire.on/dispatch` in the JS)

| Event | Sent | Heard | Detail / meaning |
|---|---|---|---|
| `vellix-outbox:changed` | `OB:411` | `P:11437`, `OB:1556` | refresh pending count / modal |
| `vellix-outbox:result` | `OB:714` | `P:11438`, `CM:126` | `{uuid, entry, response}` after server has the sale |
| `vellix-outbox:open` | `OB:1472`, `OB:1542` | `OB:1700` | `{reason:'info'\|'logout'\|'till'\|'amend'}` opens the waiting-sales modal |
| `pos-voucher-encash-scan` | `P:5285` | `VE:189` | `{code}` |
| `pos-expand` | `PG:183` (header button) | `P:139` | expand terminal |
| `pos-customer-created` | `app/Livewire/QuickCustomerCreate.php:83` | `P:5351` | `{customer:{id,business_name,phone}}`; added to list, selected (or names the return sale, `P:5366`) |
| `open-quick-customer` | `P:733`, `KT:741`, `resources/views/filament/pos/return-panel.blade.php:292`, `KS:4165` | `QC:3`, `KS:371` | open customer form |
| `open-quick-customer-checkout` | `P:2909` | `QC:4` | second instance |
| `quick-customer-saved` | `app/Livewire/QuickCustomerCreate.php:94` | `QC:5`, `KS:373` | close form |
| `quick-customer-closed` | `QC:6`, `QC:7` | `KS:372` | keyboard returns to the bill |
| `input` (synthetic) | `KS:2121`, `VS:247` | Alpine models | |
| `livewire:navigated`, `vellix-pwa:changed` | `PW:156`, `PW:40` | PWA UI only | not POS logic |

Window/document listeners the terminal installs: `keydown` (`P:5211`), `pointerdown` capture (`P:5219`, sets `touchInput`, switches `inputmode` on `[data-pad]`), `keyup`/`blur`/`focus`/`resize` (`KS:365`-`383`), `beforeunload` (`P:5762` display `bye`; `OB:1450` blocks leaving while sales wait), capture `click`/`submit` (`OB:1458`, `OB:1465`), `online`/`focus`/`visibilitychange` (`OB:1519`-`1521`, `CM:118`-`123`), `pagehide` draft flush (`VD:177`). `destroy()` removes display timers only (`P:6032`-`6044`).

## T4 HTTP requests made by the browser

| Request | Source | Body and handling |
|---|---|---|
| `POST {ws}/pos/updates` (path of `route('pos.updates')` only) | `CS:130`-`144` | JSON `{cursor,page_cursor,catalog_signature,seen,deals_version,customers_seen,held_signature,page_signature,page_hash, branch_id, recheck:[ids], active}`; headers `Accept`, `X-Requested-With`, `X-XSRF-TOKEN` from cookie else `X-CSRF-TOKEN` from meta. Response: `cursor,catalog_signature,seen,deals_version,customers_seen,held_signature,page_signature,page_hash,full,products,packaging,removed,deals[{products:[ids],...}],customers{rows,removed},held,page{}` (`CS:150`-`175`, `CM:216`-`238`). Non-2xx throws |
| `POST {ws}/pos/sales` (path + query only) | `OB:142`-`150`, `OB:664`-`678` | `{sale_id,reference,branch_id,till_id,pos_session_id,sold_at,expected_total,payload,snapshot}`; response handling in W6b-12 |
| `POST {ws}/pos/cancelled-cart` | `P:12226`-`12239` | `{cart_items, total_amount, item_count, pos_session_id, till_id}`; `X-CSRF-TOKEN` from meta; fire-and-forget |
| `GET/POST print_url[thermal80\|a4]` + `popup=1` in a window `vellix-pos-print` | `RM:85`-`96` | return receipt |
| `window.open(customerDisplayUrl + '?t=' + terminalId)` | `P:5875`-`5882` | customer display window, name `vellix-customer-display-{terminal}` |
| Page reload / navigation: `?branch_id=N` | `P:9081`-`9083` | also `?resume_held=N` read by server and removed by `history.replaceState` (`P:5409`-`5411`) |
| Livewire temporary upload | `P:10793` | replace with an upload endpoint |

## T5 Storage keys and channels

| Key | Store | Source | Content |
|---|---|---|---|
| DB `vellix-pos-catalog` v1, store `kept`, keys `whole:{catalogKey}`, `since:{catalogKey}` | IndexedDB | `CS:47`, `CS:72`, `CS:107` | `{at, data(gzip ArrayBuffer or string)}`; `{of,later,cursor,catalog_signature,seen}`. Max 3 kept (`CS:29`) |
| DB `vellix-pos` v1, store `outbox` (keyPath `uuid`; indexes `owner`,`tenant`,`sold_at`), store `meta` (keyPath `key`, `seq:{term}:{yymm}` -> `n`) | IndexedDB | `OB:152`, `OB:231`-`237` | waiting sales and receipt counters |
| `vellix.outbox.v1.t{tenant}` (+`.probe`) | localStorage | `OB:292`-`314` | fallback `{entries,seq}` |
| `vellix.outbox.seq:{term}:{yymm}` | localStorage | `OB:319`-`320` | counter high-water mark |
| `vellix.outbox.backup.{user}` | localStorage | `OB:1403` | time of last PDF/JSON backup |
| `pos.terminalId` (`T`+8 chars) | localStorage | `OB:428`-`429`, `P:5715`-`5718` | |
| `pos.cardMachine.{branch}` | localStorage | `P:5167`, `P:5181` | |
| `pos.expanded`, `pos.cartExpanded` | localStorage | `P:5653`, `P:5686` | `'1'`/absent; `'1'`/`'0'` default open |
| `pos.keyboardMode`, `pos.keyboardModeDefault` (`{layout}@{changedAt}`) | localStorage | `KS:241`-`269` | own choice is dropped when the tenant default changes |
| `pos.kbAutoPrint` (default off), `pos.kbSound` (default on) | localStorage | `KS:275`-`276` | |
| `{draftKey}`, `{draftKey}:exchange`, `{draftKey}:quotation` | localStorage | `P:5462`-`5486`, `VD:112` | `{v:1,savedAt,data}`; TTL 12 h (`P:5435`); 400 ms debounce (`VD:54`) |
| `bc:{channel}` | localStorage | `P:4560`, `CD:461` | fallback transport when no BroadcastChannel |
| `pos-customer-display:{terminalId}` | BroadcastChannel | `P:5729`, `CD:449` | W6b-20 |
| `vellix-outbox` (message `'changed'`) | BroadcastChannel | `OB:173`, `OB:416` | other tabs reload the queue |
| `vellix-outbox-flush` | Web Lock | `OB:767` | one flusher at a time (`ifAvailable`) |
| `vellix-precache-v1`, `vellix-assets-v1`, `vellix-fonts-v1` | Cache Storage | `SW:20`-`24` | |
| `XSRF-TOKEN` cookie, `meta[name=csrf-token]` | | `OB:628`-`633`, `CS:123`-`127` | CSRF |

---

## Shared rules

- S1 `cents(v) = Math.round((v + Number.EPSILON) * 100) / 100` (`P:6616`). `VellixUnlisted.round` has no EPSILON (`VU:372`). The server money rounding must be compared against both.
- S2 `money(v)` = `'Rs. ' + v.toFixed(2)` in the terminal (`P:6950`), whatever `currencySymbol` is; quantities show integers bare, else 3 decimals (`P:6954`). The customer display uses `currencySymbol` and `en-US` grouping (`CD:488`).
- S3 Browser figures are previews. The server receives prices, discounts, voucher code, points and credit note ids (`P:9037`-`9071`, `P:10879`-`10899`) and the browser's total as `expectedTotal` / `expected_total`; recalculation and trust rules belong to W6a. The browser sends **no** line VAT amount, deal discount or cart-rule discount.

---

## Flows

### W6b-01 Page boot and catalogue
- **Entry:** `{ws}/app/pos`
- **Rules:**
  - R1 With no `catalogKey` the catalogue is empty; otherwise load retries every 4 s with `The products could not be loaded. Trying again…`; "Loading products…" appears after 400 ms (`CM:15`-`31`, `P:158`).
  - R2 A kept copy (IndexedDB) is merged with its later changes; the server is asked, waiting at most 4 s; with no answer the kept copy opens (`CS:252`-`291`). No kept copy: full fetch.
  - R3 List order: `products` in-stock first then name (accent/case-insensitive); `packaging` by sub_category then name (`CS:181`-`184`). A list only gets a new array when something joins, leaves, moves or changes a searched field (`CS:206`-`246`).
  - R4 After load, in this order: restore draft, track draft, open waiting sale (amendment or `resume_held`), deduct queued offline sales from stock, run scans made while loading, start following updates (`CM:33`-`55`, `CM:60`).
  - R5 `resume_held`: resumed only if the cart is empty, otherwise info notification `Quotation {n} is in Held sales` (`P:5407`-`5420`).
  - R6 Opening balance pre-filled from `previousClosingBalance`; voucher/loyalty fields cleared when features are off; expanded state and last card machine restored (`P:5176`-`5207`).

### W6b-02 Live updates while the till is open
- **Rules:**
  - R1 Tick every 1 s; ask when `now - asked >= 5 s`, 30 s after 10 min idle, or `min(60 s, 5 s * 2^failures)` after errors. Not while hidden, offline, `checkoutOpen` or `submitting` (`CM:81`-`109`, `CM:134`).
  - R2 Ask at once when the user returns after >5 s, or on focus/online/visible (`CM:112`-`123`).
  - R3 Whole catalogue refetched when the kept copy is older than 12 h or has more than 1500 patches, the cart is empty and idle >5 s (`CS:31`-`32`, `CS:296`, `CM:108`).
  - R4 After an outbox result, the sold product ids are sent in `recheck` (`CM:126`-`128`).
  - R5 Queued sales of this branch are deducted again from any product the answer changed (`CM:138`-`166`).
  - R6 Cart lines of changed products (not bundle, unlisted or quotation lines) take the new lot data; price only if not overridden; untouched auto discount follows; notification `Prices updated` with up to 3 `“name” Rs. a → Rs. b` and `and N more`, then `. This sale was updated to match.` (`CM:174`-`211`). A batch-tracked line on a different front lot is left alone (`CM:183`).
  - R7 Deals: each product's deal replaced; changed lines get it, with notification `Deal prices updated` (`DM:9`-`42`). A deal removes an automatic discount (`DM:120`-`122`); ending a deal restores the automatic discount when the line has none (`DM:46`-`52`).
  - R8 Customers merged and re-sorted by name only if something visible changed; held list not replaced while its dialog is open (the signature is forgotten so it comes again); every key of `answer.page` overwrites the component property of that name; vouchers off removes the applied voucher (`CM:216`-`238`).

### W6b-03 Finding and adding items
- **Rules:**
  - R1 Grid filter: department (by main-category mapping or product department), main category, sub category, then text. Text matches `name sku barcode department main_category sub_category` as substring; "barcode only" matches barcode only (`VC:88`-`92`, `catalog filter` `P:6526`-`6534`). At most 200 cards rendered (`VC:31`, `P:6545`).
  - R2 Sort with a query: barcode exact 0, SKU exact 1, name exact 2, barcode/SKU prefix 3, name prefix 4, barcode/SKU contains 5, else 6; in barcode-only mode 0 exact, 1 prefix, 2 (`VC:95` onward).
  - R3 Scan/Enter order (touch, `handleScan`): printed label (code starts with `labelPrefix`, case-insensitive) -> unlisted code -> exact barcode/SKU -> the only filtered product -> `lookupBarcode` (`P:7764`-`7795`, `P:7831`).
  - R4 Label errors: `Could not read that label` / `Scan the label again` (network), `Label not usable` with server message, `Could not add that label to the cart` (`P:7844`-`7878`).
  - R5 Label line merges into the same product+lot line: serial ids are unioned and quantity = count; else quantity added (rounded to 4 dp) and capped at lot stock when stock > 0 (`P:7897`-`7917`).
  - R6 Keyboard resolve order: label -> unlisted code / `*` -> exact (products then packaging) -> bundle SKU -> a typed name with one match -> `lookupBarcode` -> result list -> not found (`KS:2207`-`2283`). "Typed name" = not a scan and contains a non-digit, non-dot, non-space. Messages: `“X” is out of stock at this branch.`, `N products match “q” — type it again to choose.`, `No product has the code “q” — N contain it. Pick one with ↑ ↓ and press Enter.`, `Nothing matches “q”. Insert sells it as an unlisted item.` / `... Check the code and scan again.`
  - R7 Out-of-stock results sort last (`KS:2030`-`2044`).
  - R8 Add: stock <= 0 without negative stock refuses, `Out of stock` / `"name" has no stock at this branch. Its price is Rs. x.` (`P:7000`, `P:7114`-`7119`). Negative stock allowed = tenant setting **or** a quotation is on the bill (`P:4698`).
  - R9 Not batch tracked: use front lot; else `price_min` > 0 as a synthetic lot; else lot picker with `No price on file — price this product on a GRN.` (`P:7007`-`7023`). Batch tracked: `lot_count` 0 -> same message; 1 with front lot -> add; else `productLots` and auto-add when only one shelf lot (`P:7026`-`7086`). Load error `Could not load lots — check the connection and try again.`
  - R10 New line quantity = `min(1, available)` if available > 0 else 1. Same product+lot: +1, capped at line stock unless negative allowed; at cap `No more to add` (`P:7204`-`7232`, `P:7103`).
  - R11 Bundle: +1 to existing, else line at `sale_price`, VAT 0 (`P:8614`-`8632`).

### W6b-04 Lines: quantity, amount, unit price, lot, serials
- **Rules:**
  - R1 `setQty`: blank/NaN = 0; serial lines rounded to integer; clamp `0..stock` (no cap if negative allowed or stock <= 0); <= 0 removes; change of qty clears serials. Gift voucher line can only be removed (`P:8640`-`8659`). Step 1 or 0.1 for fractional units (`P:6606`).
  - R2 Line amount: if `lineAmountChangesQuantity`, qty = `amount / price` clamped (no rounding here); blank removes. Else (needs `canEditUnitPrice`) unit price = `cents(amount / qty)`, warning `Enter a line amount that gives a positive unit price.` (`P:8663`-`8691`).
  - R3 Unit price input: `^\d+(\.\d{1,2})?$`, 0.01..99999999.99, else `Enter a unit price above zero with at most two decimals.`; with `pos_price_change` approval the password comes first, then the dialog (`P:7248`-`7266`).
  - R4 Price change modes: `sale` (this sale only, `price_sale_only=true`), `current` (save with checkout), `select` (pick another lot, then apply), `new` (create a batch; with negative stock it is created silently with quantity 0) (`P:7281`-`7376`).
  - R5 `applyLinePrice`: `price_override = |price - _base_price| >= 0.005`; override drops the quotation link; approval asked when it changes; then discount-limit check (`DL:187`-`211`).
  - R6 4-digit price-change password kept on the line, sent only in the checkout payload, never in the draft (`DL:223`-`262`, `P:5473`, `P:9058`).
  - R7 Quick batch: `Enter opening stock above zero.`, `Enter a selling price above zero.`, `Select a branch first.` (`P:7382`-`7404`). Quick product (optional Administrator password): name, department, main category, quantity > 0, price >= 0.01 (`P:7596`-`7634`).
  - R8 Lot picker: stock shown = server available - quantity in queued offline sales of this branch; lots at 0 hidden unless negative stock; "legacy" (0) lots hidden until toggled when the user can override batch or it is not the FEFO front; `remaining` = on shelf - in cart (1 if negative allowed); "next" = lowest `sell_order` non-legacy (`P:8742`-`8862`). Without `canOverrideBatch` only the FEFO-front lot can be picked (`P:8951`).
  - R9 Moving a line to a lot already on the bill merges quantities (capped) (`P:7170`-`7182`).
  - R10 Serials: at most `max(1, round(qty))` selected (`P:9025`-`9033`); keyboard pay refuses until selected = quantity (`KS:3231`).
  - R11 `hydrateCart` (resume, amend) rebuilds lines from `{header:{customer_id,discount_type,discount_value,exchange,quotation,employee_ids}, items:[...]}`; a fixed discount equal to `max_discount` is re-marked automatic (`P:10370`-`10444`).

### W6b-05 Unlisted items and gift vouchers
- **Rules:**
  - R1 Code entry: exact code (upper-cased) or `*` (`P:7970`-`7992`). Default line from a code: price 2 dp, qty 1, rate as discount, VAT 0, `needs_price` when no price (`P:8058`-`8089`). Payment blocked: `Enter the unit price of {name} first.` (`P:10505`).
  - R2 Four-field solver `net = qty * price - discount`: solve the field never typed (order net, unit_price, discount, quantity), else the one typed longest ago; skip negative/zero results; qty 4 dp, money 2 dp (`VU:63`-`144`). A `%` discount (max 100) is a rate and is never solved (`P:8490`, `VU:157`-`227`).
  - R3 `toLine`: discount type = rate type, else `fixed` with per-unit value `round(discount/qty)`, else none (`VU:303`-`322`). Preview total = `serverNet` (`VU:338`-`348`). Valid: name non-blank, qty > 0, price >= 0, net >= 0 (`VU:285`). Default name `Other N` (`VU:50`).
  - R4 Gift voucher: needs a bill of its own (`A gift voucher is sold on a bill of its own. Finish or hold this bill first.`; duplicate `Gift voucher X is already on this bill.`) (`P:8206`-`8214`). Price 0.01..99999999.99; non-balance value > 0 and % <= 100; expiry not before today; line qty 1, VAT 0 (`P:8241`-`8304`). Blockers: `A gift voucher is sold on a bill of its own. Take the other items off, or the voucher.` / `A gift voucher is sold at its full value: take the discount, voucher, points or exchange off this bill.` (`P:8103`-`8112`). No hold, no voucher (`P:12251`, `P:10578`), no cart rule (`P:6688`).

### W6b-06 Totals and discounts (in calculation order)
- **Rules:**
  - R1 `raw = qty * price`; `lineGross = cents(raw)` (`P:6624`-`6629`).
  - R2 Line discount: percentage `raw*v/100`, fixed = **per unit** `v*qty`; clamp `0..raw`; cents (`P:6632`-`6637`).
  - R3 Deal discount: same formula, clamped to `raw - lineDiscount`; none on quotation lines (`P:6646`-`6657`).
  - R4 `lineNet = cents(raw - line - deal)` (`P:6662`). `grossSubtotal`, `lineDiscountTotal`, `dealDiscountTotal` are plain float sums; `netSubtotal = gross - line - deal` (`P:6672`-`6680`, `P:6727`).
  - R5 `vatTotal` (0 if disabled) = sum of `cents(lineNet * vat_rate/100)` per line, exclusive VAT, **before** bill discounts (`P:6721`-`6723`).
  - R6 Cart rule: eligible `= netSubtotal + vatTotal`; highest `min_cart_value` reached; percentage or fixed, clamp to eligible and `max_discount_amount`; round 2 dp; none for quotation or gift voucher (`P:6688`-`6713`).
  - R7 Invoice discount = `cents(clamp(type amount, 0, netSubtotal))`; fixed here is the whole amount (`P:6665`-`6668`, `P:6733`).
  - R8 `netTotal = cents(max(0, gross - line - deal - invoice - cartRule + vat))` (`P:6737`). Invoice discount and cart rule are both computed on the pre-discount base.
  - R9 Voucher: recomputed from `rule` on eligible `netSubtotal+vatTotal` (ignores invoice discount): 0 if below `minimum` (tolerance 0.0001); balance = `min(balance, eligible)`; percentage/fixed capped by `maximum`, cents (`P:6745`-`6761`). Without rule: server's `discount`. Forfeit for single-use balance = `balance - used` (`P:6766`-`6770`).
  - R10 Loyalty: requested = `min(input, balance)`, 0 if below program minimum; `discount = cents(points/redemption_rate)`; owed = `netSubtotal+vat - invoice - voucher - cartRule`; if discount > owed+0.001 then discount = owed and `points = cents(discount*rate)`; below minimum -> nothing (`P:6789`-`6821`). The payload sends `redeem_points: redeemPoints` (the requested figure, not the reduced one) (`P:10892`).
  - R11 Credit notes used = `min(selected, max(0, netTotal - voucher - loyalty - exchange), credit_balance)` (`P:6830`-`6835`).
  - R12 `amountPayable = max(0, netTotal - voucher - loyalty - credit - exchange)` (`P:6865`). `expectedInvoiceTotal = cents(max(0, netTotal - voucher - loyalty))` (credit and exchange excluded) (`P:11215`).
  - R13 Cart count = sum of quantities (`P:6595`).

### W6b-07 Discount limits and approvals
- **Rules:**
  - R1 A line is governed when limits are on, not bundle/unlisted, has `limit_price` (quotation lines only if manually discounted) (`DL:34`-`38`). Below limit when reduced (discount > 0.0001 or price < listed - 0.005) and `lineNet + 0.01 < cents(limit*qty)` (`DL:44`-`52`).
  - R2 Bill discount room: `room = sum(max(0, net - limit*qty))`; beyond when `cents(discount * min(1, governed/bill)) > room + 0.01`; max without password `floor(room*bill/governed*100)/100` (`DL:57`-`86`).
  - R3 Automatic discount = lot `max_discount` as fixed per unit (not with a deal); it follows lot/price changes while untouched; capped to `price - limit` (`DL:141`-`171`).
  - R4 Reasons: `“name” at Rs. x — cashier limit Rs. y`; `Bill discount of Rs. x — cashiers may give Rs. y` (`DL:89`-`97`).
  - R5 Code dialog: digits only; `Enter the password or code.`; offline `There is no internet connection, and a code can only be checked online.`; a returned `hint` stores `discountApproval={code,hint}` and `discount_code` goes in the payload (`DL:352`-`387`, `P:10885`). Complete sale is held until approved, except amendments (`DL:394`-`398`).

### W6b-08 Customer, credit, loyalty, voucher
- **Rules:**
  - R1 Selecting a customer resets credit notes, overpay action to `cash`, voucher and points; context loaded, stale answers dropped, errors -> empty (`P:10447`-`10486`).
  - R2 `requiresCustomer = remaining > 0.005 || creditNotesAmount > 0` (`P:6897`).
  - R3 Credit blocker messages (credit off / walk-in only / customer not allowed / limit: `{name} has Rs. a of their Rs. b credit limit left — take at least Rs. c more.`) (`P:6907`-`6934`).
  - R4 Voucher field accepts a scan only while focused in `[data-pos-voucher]` (`P:10605`). Issue voucher: needs mode, types, items, no voucher applied; password step in `password` mode; validity date = today + `validity_days` (`P:10625`-`10699`); errors `Choose a voucher type.`, `Enter the voucher value.`, `Enter the discount.`; issued one is applied (`P:10732`-`10784`).
  - R5 Voucher preview in the issue form: balance type `min(value,total)`, else fixed or percentage with cap, clamped to total (`P:10632`-`10644`).

### W6b-09 Payments and splits
- **Rules:**
  - R1 Quick cash: `ceil(remaining/step)*step` for 100, 500, 1000, 5000, strictly above due, de-duplicated (`P:10534`-`10543`). Keypad: max 9 whole digits, 2 decimals (`P:10557`, `P:6283`-`6296`).
  - R2 `addPayment`: amount = typed or `remaining`; > 0; non-cash may not exceed `remaining + 0.001`; required custom/method fields; amount rounded 2 dp (`P:10809`-`10816`, `P:6881`).
  - R3 Required: reference for card, bank_transfer or `requires_reference`; card last-4 optional but must be 4 digits; card machine when any exist (auto when only one); cheque number, bank, date when `requires_cheque_fields` (`P:5119`-`5162`). Attachment upload in progress blocks (`P:10524`).
  - R4 Payload per tender: `{method, amount, reference, cheque_number, cheque_bank, cheque_branch, cheque_date, custom_fields, card_number?, card_machine_id?}`; card number = last 4 digits (`P:10805`, `P:10826`).
  - R5 `buildSplits`: walk tenders in order with budget = `amountPayable`, each `min(amount, budget)`, stop at budget <= 0.005. So the excess is trimmed from the **last** tenders (`P:10853`-`10874`). `overpay = tendered - payable`; `overpay_action` sent only if > 0.001 and a customer is selected; `overpay_amount` 2 dp if > 0.001 (`P:10893`-`10894`). Choices `cash` / `credit_note` (`P:3454`-`3465`).
  - R6 `cashChange = max(0, pmAmount - remaining)` when cash (`P:6884`).
  - R7 Payload: `{items, payments, discount: invoiceDiscountAmount, discount_code, customer_id, employee_ids, order_notes, credit_note_ids, is_ta_invoice, voucher_codes, redeem_points, overpay_action, overpay_amount, exchange?{...,cash_back,cash_back_password}, quotation_id?}` (`P:10879`-`10919`, `XC:162`). Item: `{product_id,bundle_id,is_unlisted,unit_id,main_category_id,sub_category_id,unlisted_item_code_id?,name,quantity,price,price_override,price_sale_only,price_approval_password?,vat_rate,batch_id,serial_ids,discount_type,discount_value,quotation_item_id?,gift_voucher_code?,gift_voucher_terms?}` (`P:9037`-`9071`).

### W6b-10 Complete sale (server path)
- **Rules:**
  - R1 Open checkout: exchange cover, exchange blocker, gift blocker, unpriced unlisted; default method stays or first (`P:10490`-`10519`).
  - R2 `canComplete` = not submitting, cart non-empty, customer when required, loyalty minimum, no exchange blocker (other than short) (`P:6937`-`6943`).
  - R3 Sale id = 26-char ULID kept per identical payload (JSON signature), so a retry after no answer reuses it (`P:10926`-`10947`, `OB:192`-`199`).
  - R4 Draft cleared before the call, saved again on failure (`P:11001`, `P:11015`, `P:11026`).
  - R5 No answer message: with instant blockers `There is no internet connection|The server did not answer, and this sale cannot be completed offline: <reasons> Your cart is kept. ...`; else `The server did not answer, so the sale may not have gone through. Your cart is kept: check the connection and press Complete Sale again. It will not be charged twice.` (`P:11194`-`11209`).
  - R6 `price_changed`: cart takes `prices.cart_rules` and `prices.lines[i]` (by position, same product/bundle) `{price,batch_id,limit_price,max_discount,deal}`; if the total moves: `Prices changed since this bill was rung up. The total is now ... Tell the customer, check the payment, then confirm again.`, else ` Reload the page to get the current prices.` appended (`P:11023`, `DM:62`-`115`). `discount_limit`+`needs_code` opens the code dialog and resubmits; `exchange_cash_back` reopens cover; `price_change_approval` drops the password and re-asks (`P:11030`-`11048`).
  - R7 Success: stock deducted locally, reconciliation -> `expected_cash`, display and keyboard capture, cart reset, "sale complete" with `result.receipt` (`P:11051`-`11098`).

### W6b-11 Instant sale and offline queue
- **Rules:**
  - R1 Instant (no server wait) is the **default** whenever there are no blockers, online or not (`P:10991`). Blockers: outbox unavailable; no till shift; amendment; exchange; quotation; price override; approval required; unpaid with no customer; customer balances unknown while used; gift voucher sale; cart below voucher minimum (`P:11163`-`11177`).
  - R2 Entry: `{uuid, branch_id, till_id, till_name, pos_session_id, cashier, sold_at, expected_total, payload:{...checkoutPayload, expected_balance}, snapshot}` with `expected_balance = remaining` for a customer else 0 (`P:11288`-`11308`, `P:11220`). Stored before the screen changes; if storage refuses, falls back to the server path (`P:11314`-`11318`).
  - R3 `enqueue` adds `uuid` (upper), owner, tenant, user, `created_ms`, `attempts: 0`, `state:'pending'`, `saved_at:null`; an existing uuid is returned unchanged (`OB:466`-`478`, `OB:505`-`509`, `OB:540`).
  - R4 Receipt number = `term + yymm + 5-digit sequence`; term = `T{till_id}` or first 5 chars of the terminal id; counter = `max(stored, high-water)+1`, seeded from server `receiptNumbers` (keys match `^(.+)(\d{4})$`) (`OB:483`-`523`, `OB:324`-`329`, `P:11435`, `P:9153`).
  - R5 IndexedDB first (strict durability), localStorage fallback; fallback rows moved back when the DB opens (`OB:263`-`366`, `OB:376`-`404`). Entries shown = tenant and owner match, oldest first; others counted (`OB:331`-`346`). Status messages `OB:1510`-`1515`.
  - R6 Receipt is rendered in the browser from the snapshot (`receiptSnapshot`, `P:11225`-`11279`) in the tenant's template, with Code128 barcode of the reference (digits after a leading T/I) (`OB:82`-`119`, `OB:777`-`787`); lines `Served by`, `Till`, `Receipt No`, tendered/change, paid = paid + credit notes, balance due (`OB:795`-`880`).
  - R7 Sync text: `Saved · sending to the server…`, `Saved on this computer · it will sync automatically`, `Invoice N`, `Saved · a manager will review it` (`P:11362`-`11371`). Actions needing an invoice id refuse with `Not on the server yet` (`P:10303`, `P:9901`, `P:10126`).

### W6b-12 Replay and the waiting-sales screen
- **Rules:**
  - R1 Flush on load, every 15 s while non-empty, online (forced), focus, visible; oldest first; `stuck` skipped unless forced; stops at `auth` or `network`; one flusher via Web Lock (`OB:154`, `OB:746`-`772`, `OB:1487`, `OB:1518`-`1521`). One in-flight send per uuid (`OB:733`-`743`).
  - R2 Responses (`OB:680`-`729`): fetch error -> `pending`, `No connection to the server.`, health offline. 401/419 -> `auth`, `You were signed out. Sign in again to send this sale.` 403/422 -> `stuck`, server message or default. Other non-2xx (including 429) -> `pending`, `<reason> (error N, trying again)`, offline (reasons `OB:650`-`657`). `{stored:true,status in posted|resolved|needs_review|voided}` -> **remove** and emit result. Other `stored:true` -> keep pending. Anything else `The server gave an unexpected reply. Trying again.` Each failure increments `attempts`.
  - R3 Terminal on result: updates reconciliation for the same session; `posted`/`resolved` fills invoice id/number; `needs_review` sets `syncIssue` with `response.message` or `The server could not post this sale.` (`P:11375`-`11417`).
  - R4 Leaving is warned while entries wait, except same-origin link clicks and POST forms; **logout is blocked** and opens the modal (`OB:1450`-`1475`). Till close is blocked while anything waits (`P:9341`-`9350`).
  - R5 Modal: retry one/all, print one/all (80 mm), save PDF (browser-built, 42-column Courier), download JSON `{v:1,exported_at,tenant,entries}`, load backup (same tenant only: `That backup belongs to a different workspace.`, `That file is not a sales backup.`), delete only after a backup (`saved_at`) with confirm (`OB:1341`-`1444`, `OB:1619`-`1638`, `OB:1744`). Backup nudge after 10 min (`OB:156`, `OB:1577`-`1583`). Storage persistence requested; low space < 20 MiB (`OB:1491`-`1500`).
  - R6 Badge shows `N pending sync` and opens the modal (`BG:40`-`44`).

### W6b-13 Hold, resume, discard, clear, draft
- **Rules:**
  - R1 Hold: not with empty cart or while holding; on success reset cart and prepend the held sale (`P:12242`-`12288`).
  - R2 Resume over a non-empty cart asks for confirmation (`P:12292`-`12307`).
  - R3 Discard: with `pos_held_sale_delete`, 4-digit `Enter the 4-digit Administrator password.` (`HD:15`-`87`).
  - R4 `resetCart` clears cart, exchange, quotation, payments, TA flag (back to `canMarkAsTa`), discount, approvals, notes, employees, customer, voucher, points; **and first posts a cancelled cart whenever cart is non-empty and a session is open** (`P:12186`-`12239`); it is called on clear, after both checkout paths and after hold (`P:2803`, `P:11085`, `P:11327`, `P:12276`, `KS:1877`).
  - R5 Draft restore: each line reconciled with today's catalogue (bundle price, lot price, stock cap, serials cleared, missing products removed; kept price edit only with `canEditUnitPrice`); notification `Unsaved cart restored` / `Unsaved cart could not be restored` (`P:5488`-`5642`).
  - R6 Keyboard clear (F6) keeps an undo entry; Ctrl+Z restores bill, customer, discount, notes, exchange (`KS:1857`-`1878`, `KS:1881`).

### W6b-14 After the sale
- **Rules:**
  - R1 Recall last bill (F2) needs an empty cart: `Hold (F4) or clear (F6) this bill first: the last bill opens over an empty one.`; fetches `recentBills(null,1)`; `No bills on this shift yet.` (`P:11884`-`11929`).
  - R2 Reprint (F3): list 30, search or scan selects exact code; Enter 80 mm, Shift+Enter A4; needs `can_print` (`P:11934`-`12034`).
  - R3 Edit sale (amend): refused while amending, offline-only receipt, or non-empty cart; messages `P:10291`-`10342`; needs `allowAmend` (`P:10285`).
  - R4 Payment correction blockers: `Add what the customer paid.`, `Only cash can be handed over above the sale total.`, `A walk-in sale has to be paid in full.`, `Credit sales are not allowed — the sale has to be paid in full.`, `Each card payment names its card machine — remove it and add it again with one.` (`P:9870`-`9887`). Cash loaded = paid + change (`P:9945`).
  - R5 Employee edit and TA toggle update the receipt and drawer balance (`P:10205`-`10241`, `P:11844`-`11872`).
  - R6 Printing: popup window first, else hidden iframe; `@page` 80 mm or A4; waits for images, 2-2.5 s fallback; second print suppressed for 2.5 s (`P:11500`-`11726`).

### W6b-15 Returns and exchange
- **Rules:**
  - R1 Needs `isms_returns.create` (`You do not have permission to take returns.`); 'pos_return' approval asks `Enter the Return approval password.` (`RM:1`-`61`).
  - R2 Find by invoice code, product or customer (Alt+1/2/3); scan in product basis matches `scan_code|barcode|sku` else `No sold product matches this code. Check the code or search by name.` (`RM:223`-`235`, `RM:439`-`464`).
  - R3 Line quantity = clamp to `returnable`; line amount = `cents(paid_total (or qty*unit_price) * q / sold)`; total sum; refund = `min(total, sale.refundable)` (`RM:521`-`584`).
  - R4 Default method: `exchange` when `canCheckout` (`P:5186`), else cash (`RM:486`-`515`).
  - R5 Blockers: `Say how much of each line is coming back.`, `Choose how the money goes back.`, `Choose the card machine the refund goes back through.`, `This reason needs a note saying what it is.`, `Choose why the goods are coming back.`, `Explain why the goods are not being added back to stock.` (`RM:616`-`631`). Damage reasons: not added back, not return box (`RM:723`-`725`, `RM:785`-`787`).
  - R6 Confirm: idempotency `request_key` (UUID) reused until success (`RM:715`, `RM:774`). Return: stock quantities set from reply, drawer updated, toast `Return N` (`RM:804`-`838`). Exchange: nothing booked; staged on the bill (`RM:732`-`756`, `P:12042`-`12067`).
  - R7 Exchange credit = staged amount; uncovered = `credit - expectedInvoiceTotal`; `Buy Rs. x more to cover the Rs. y return amount.` or `Add the replacement items to the bill.` (`P:6844`-`6861`, `XC:19`-`42`). Cash back of the difference needs approval (4 digits `Enter the 4-digit approval password.`), tied to the exchange key, valid while uncovered <= approved+0.001 (`XC:26`-`30`, `XC:115`-`158`).

### W6b-16 Till open, close, cash movement, reports
- **Rules:**
  - R1 Open/close need a connection: `Cannot open the till offline` / `Cannot close the till offline` (`P:9182`-`9196`, `P:9261`).
  - R2 Opening: amount >= 0; hidden previous balance needs password first; `pos_till_management` = 4-digit password; difference > 0.001 (or override when normal-cash-only) needs a reason, `other` needs a note (`P:9163`-`9175`, `P:9269`-`9298`).
  - R3 Close: variance = counted - expected (blank counted = 0 in the figure, sent as null); reason when |variance| > 0.001; when cash is hidden the server's error text switches the reason field on (`P:9390`-`9401`, `P:9442`-`9495`).
  - R4 Password keys only accepted as exactly 4 digits before reveal (`P:9218`).
  - R5 Cash movement: amount > 0; `out` needs a reason; note if reason requires; `out` > available blocked only when `canSeeTillCash` (`P:9750`-`9766`); receipt printed on request (`P:9803`-`9818`).
  - R6 TA report: `pos_cash_out` approval, printed via 80 mm iframe, `Could not print TA report.` (`P:9499`-`9571`).

### W6b-17 Voucher cash-out
- **Rules:**
  - R1 Steps approve (mode `password`) -> code -> confirm -> done (`VE:56`-`70`).
  - R2 New-code quote: `commission = rate<=0 ? 0 : percentage ? face*min(rate,100)/100 : rate`, `round(min(commission,face),2)`, payout = face - commission (`VE:42`-`49`).
  - R3 `approval_required` returns to the password step; on a network error `Could not reach the server. Check whether the voucher was paid (Till History) before trying again.` (`VE:146`-`176`).

### W6b-18 Keyboard shortcuts
- **Rules (keyboard layout, `kbOnKeydown` `KS:2422`):**
  - R1 Priority: mode toggle -> quick customer / foreign element ignored -> price dialog -> shared dialog (Esc only) -> print prompt -> Shift+F1 help -> lot, customer, held, discount, serial pickers -> payment -> bill grid (`KS:2423`-`2494`).
  - R2 Ctrl+Alt+K toggles touch/keyboard (not AltGr) (`KS:388`-`390`).
  - R3 Global (`KS:2547`-`2625`): F1 employees or start billing; F2 recall; F3 reprint; F4 hold; F5 held; F6 / Ctrl+Delete clear; F7 A4; F8 pay/confirm; F9 bill discount; F10 edit payment; Insert / Ctrl+I unlisted; Ctrl+P print; Alt+V voucher, Alt+Shift+V issue; Alt+G gift; Alt+C customer; Alt+R return.
  - R4 Search bar (`KS:2754`-`2860`): Enter submits, or with nothing typed goes into the last line (ignored within 150 ms of typing); `+`/`-` bump last qty; `3*` sets last qty; `n%` discount; `*` alone goes to qty (unless unlisted codes exist); Space pays; ↑↓ results/rows; Tab/→ next field; PageUp 10 rows; Home first; Delete removes; Esc; Ctrl+Z.
  - R5 Numpad Enter twice on the empty bar opens payment; first press says `Press Enter on the number pad again to pay Rs. x.` (`KS:632`-`655`, `KS:2669`-`2681`).
  - R6 Entry qty box: Enter/Space/←/↑/Esc (`KS:2865`-`2925`). Grid cells: order item, lot, qty, price, discount, total; Enter stops lot, qty, discount; price editing needs Enter twice within 1500 ms (`KS:99`-`110`, `KS:1470`-`1486`).
  - R7 Cell input: qty number <= 99999 (0 removes; `“x” looks like a barcode, not a quantity.`; serial lines whole), capped with `Only n of “name” available — quantity capped.`; price 2 dp 0.01..99999999.99; discount `10%` or per-unit amount <= price, blank/0 clears; total < 10000000 sets qty = `total / (price - unit discount - unit deal)`, 0 removes (`KS:1514`-`1710`).
  - R8 Payment (`KS:3216`-`3630`): opens on cash; card/transfer (and cash when confirmation not required) pre-filled with remaining; Space/Enter/F8 confirm (ignored 200 ms after opening); typed `^(\d+(\.\d{0,2})?|\.\d{1,2})$`; blank with balance asks for the amount; Ctrl+Enter leaves balance on account (needs customer); ←→ method; Backspace on blank removes last tender; Alt+T TA; Esc back.
  - R9 Scanner vs hand: keys <= 35 ms apart are one burst; 250 ms pause rule (`KS:89`-`94`, `KS:1922`-`1932`, `KS:2139`).
  - R10 After sale: print prompt (or auto-print when `pos.kbAutoPrint`); Enter prints, Esc closes, any other printable starts the next bill (`KS:3668`-`3757`). Shift tapped alone (< 600 ms) prints 80 mm, Alt+Shift A4 (`KS:769`-`796`). Sale-complete: Alt+T, Alt+E, Tab edits the sale (`KS:2488`, `KS:2634`-`2646`). Help list `KO:35`-`106`.
  - R11 Multiplier: entry qty or `3` then scan adds 3 (`KS:1778`-`1800`, `KS:2163`-`2193`). Beep and notices: `kbBeep`/`kbFlash` (`KS:801`-`845`).
- **Rules (touch layout, `P:6067`-`6213`):**
  - R12 Order: keypad Esc -> dialog arrows/Enter -> (keyboard mode) -> Ctrl+Alt+K. F1 employees/search, F2 recall, F3 reprint, F4 hold, F5 held, F6 clear confirm, F8 checkout; Esc closes dialogs in a fixed order (held delete, exchange cover, voucher encash, voucher issue, approvals..., return confirm, return, payment edit, sale complete, rest) (`P:6114`-`6213`).
  - R13 Modal arrow/Enter navigation (`MK:78`-`129`). On-screen keypad only for touch/pen (`P:6220`-`6428`). Employee picker: id exact first, max 50, Enter toggles (`P:12131`-`12183`).

### W6b-19 Barcode scanner routing
- **Rules:** one global capture in `VS` (fields marked `data-scan-ignore` keep their own input, `VS:179`; handlers chosen by focus, `VS:118`-`131`). The POS handler order: open keypad swallows; voucher cash-out; keyboard mode `kbOnScan`; focused voucher field; reprint; return; gift code step; while any of lot picker, checkout, held, till, withdraw, receipts, payment edit, sale complete, clear confirm, unlisted, employee dialogs is open the scan is discarded; else `handleScan` (`P:5275`-`5342`). Keyboard mode queues scans and can take one as the lot choice or next item (`KS:2311`-`2420`).

### W6b-20 Customer display
- **Entry:** `{ws}/pos/customer-display?t={terminal}` (needs `pos.access`, else 403; feature off 404; `no-store`) (`routes/web.php:280`-`296`); screen button (`P:586`).
- **Protocol:**
  - R1 Terminal -> display: `{type:'state', payload}` on every change (only if JSON differs) and every 5 s; `{type:'bye'}` on unload/destroy (`P:5740`-`5764`, `P:6042`).
  - R2 Display -> terminal, all with `from:'display'`: `hello` (every 1.5 s until first state, 30 s max; and every 3 s when link dead), `ping` (3 s), `goodbye`, `lookup {phone}`, `clear-customer` (`CD:966`-`994`, `P:5898`-`5930`). Terminal considers it gone after 15 s silence; display shows `Reconnecting` after 12 s (`P:5757`, `CD:980`).
  - R3 Payload `{shop:{branch,currency,...}, numpad, phase: complete|payment|sale|idle, count, lines:[{k,name,qty,unit,price,gross,discount(line+deal),net,deal}], totals:{gross,vat,savings,credit,payable}, cartRuleLabel, payment:{tendered,remaining,change,methodLabel,...}|null, customer:{id,name,points,tier,lifetime}|null, lookup, done}` (`P:5774`-`5831`). savings = line + deal + invoice + cart rule + voucher + loyalty (`P:5839`-`5844`).
  - R4 Thank-you data `{invoice,total,change,savings,earned,balance}` held 25 s; change 0 when the overpay is kept as credit; instant sales have null invoice (`P:6000`-`6024`, `P:11325`).
  - R5 Phone lookup runs in the terminal over the loaded customers: digits only, >= 7; equal, or last >= 9 digits equal; none `We could not find that number. Ask the cashier to sign you up.`; several `More than one account uses that number — please ask the cashier.`; one selects the customer. Off for walk-in-only or numpad off (`P:5942`-`5992`).
  - R6 Display: keypad max 15 digits, `Continue` from 7; physical keys 0-9, Backspace, Enter, Esc/Delete (`CD:675`-`712`). Scenes wait/idle/greet (4.2 s on new customer)/sale/pay/done; "Change due" when remaining <= 0.004 and tendered > 0 (`CD:815`-`820`, `CD:889`-`894`, `CD:946`-`953`). `shop.currency` overrides the injected symbol (`CD:902`).
  - R7 Toggle: closes an existing named window, else opens a 1280x800 popup; blocked -> `Allow pop-ups for this site` (`P:5847`-`5895`).

### W6b-21 Service worker and offline behaviour of the page
- **Rules:**
  - R1 Only GET without Range. Same-origin navigations: network (navigation preload), on failure `offline.html` (**the POS page itself is never cached**, so a reload offline loses the terminal; queued sales stay) (`SW:87`-`98`, `SW:120`-`133`).
  - R2 `build/` cache-first; `js|css|fonts|images|vendor`, favicons, `livewire-*`, app icons stale-while-revalidate (max 250); Google/Bunny fonts (max 40); `no-store` never cached; POSTs untouched (`SW:41`-`46`, `SW:106`-`117`, `SW:173`-`195`).
  - R3 Install precaches offline page and two icons and skips waiting; activate deletes other `vellix-*` caches and claims clients; message `SKIP_WAITING` (`SW:48`-`81`). The static path patterns must be updated for the new app's asset URLs.

### W6b-22 Print views (server-rendered; data contract only)
- **Rules:**
  - R1 `till-document` wraps thermal (`session-close-80`) or A4 (`till-session-a4`), with Print button, paper switch and PDF link (routes `till-sessions.print`/`.pdf`), auto `window.print()` 250 ms after load (`resources/views/pos/print/till-document.blade.php:55`, `:58`, `:63`, `:65`, `:71`).
  - R2 80 mm close report: title `CASHIER CLOSING REPORT` / `TILL STATUS REPORT` / till report; opening float, cash sales, refunds, cash in/out with lines, voucher cash-outs, expected, counted, variance (`Overage — more cash than expected` / `Shortage — less cash ...`); cash-hidden variant; optional extended block including `Cancel Bill Count/Amount` and on-hold counts (`resources/views/pos/print/session-close-80.blade.php:58`, `:86`, `:125`-`:137`, `:149`-`:195`).
  - R3 `cash-movement-80`: `CASH IN`/`CASH OUT`, till, session, cashier, amount, reason, note, balance after (`resources/views/pos/print/cash-movement-80.blade.php:51`-`:72`).
  - R4 `voucher-encashment-80`: voucher, type, holder, value, commission, cash paid, approver (`resources/views/pos/print/voucher-encashment-80.blade.php:47`-`:75`).
  - R5 A4 session and history reports: figures and activity table (`resources/views/pos/print/partials/till-a4-session.blade.php:60`-`:232`, `resources/views/pos/print/till-history-a4.blade.php:30`-`:125`).
  - The figures themselves come from services (W6a/W6c).

---

## Doc disagreements

Docs were not compared line by line in this part (`docs/pos-live-updates.md`, `docs/pwa.md`, `docs/till-closing.md` belong with this code); none recorded.

## Suspected PHP bugs

1. **Every completed or held sale is also recorded as a cancelled bill.** `resetCart()` posts to `pos/cancelled-cart` whenever the cart is non-empty and a session is open, and it runs after successful checkout, instant sale and hold (`P:12186`-`12189`, `P:11085`, `P:11327`, `P:12276`); the controller stores it unconditionally (`app/Http/Controllers/CancelledCartController.php:17`) and the close report counts all rows (`app/Services/PosSessionService.php:569`-`572`). Fix: post only from the clear-bill actions.
2. **Cash movement can be recorded twice.** The button is disabled by `submitting`, which `submitCashMovement` never sets (`P:1898`, `P:9769`-`9781`). Fix: set a busy flag.
3. **Cancelled cart never carries the till.** `till_id: this.selectedTill?.id` but no `selectedTill` exists (`P:12237`). Fix: `selectedTillId`.
4. **Barcode lookup ignores the branch.** `this.branchId` is not a property; null is sent instead of `selectedBranchId` (`P:7806`). Check how `lookupBarcode` defaults it (W6a).
5. **Loyalty points sent are not the capped figure.** When the discount is reduced to the amount owed, `redeem_points` still sends the requested points (`P:6814`-`6816`, `P:10892`). Harmless only if the server caps (W6a).
6. A rejected upload call leaves `uploadingField` set and payment blocked (`P:10793`-`10800`); `loadReceipt` has no catch, so a network error leaves the receipt "loading" (`P:11463`-`11469`); `resume` has no error handling (`P:12302`).
7. `submitQuickProductApproval`/`closeQuickProductApproval` are defined twice (`P:7499`-`7575`). Dead code only.

## UNCLEAR

- UNCLEAR: should the new app keep bug 1 for parity (report figures depend on it)? Needs a decision.
- UNCLEAR: `answer.page` may overwrite any component property (`CM:235`); the exact key list is set by `app/Services/Pos/TerminalChanges.php` (W6a must enumerate it).
- UNCLEAR: exact catalogue row and `hydrateCart` field sets are server-defined; this list names only the fields the browser reads.

## Coverage

| Ledger path (this part) | Flows |
|---|---|
| `resources/views/filament/pages/pos.blade.php` | T1-T5, 01, 03-16, 18-20 |
| `resources/views/filament/pos/keyboard/*` | 03, 04, 09, 13, 14, 18, 19 |
| `resources/views/filament/pos/{catalog-methods,catalog-store}` | 01, 02 |
| `.../discount-limit-methods, discount-approval, discount-approval-status, discount-popover, price-change-approval` | 04, 07 |
| `.../deal-methods` | 02, 10 |
| `.../return-methods, return-panel, return-state, return-approval` | 15 |
| `.../exchange-cover, exchange-cover-methods, exchange-strip` | 15 |
| `.../held-delete, held-delete-methods` | 13 |
| `.../voucher-encash, voucher-issue` | 17, 08 |
| `.../bill-employees, checkout-employees, employee-edit, employee-multiselect, employee-picker, checkout-notes` | 09, 14, 18 (markup only; employee ids and notes go in the payload) |
| `.../cash-out-approval, stock-withdrawal-approval, quick-product-approval` | 04, 16 |
| `.../modal-keys, reprint-dialog` | 18, 14 |
| `.../grid-header, product-card, serial-chips` | markup only, no rule beyond 03/04 |
| `resources/views/filament/partials/pos-outbox-script, pos-outbox-badge` | 11, 12 |
| `resources/views/pos/customer-display.blade.php`, route `pos.customer-display` | 20 |
| `resources/views/pos/print/*` | 22 |
| `public/sw.js` | 21 |
| Shared globals (not in my ledger rows, needed by the kept JS): `VC`, `VD`, `VS`, `VU`, `PW` | referenced in 01, 03, 05, 13, 19 |

Left to **W6a** (server): `app/Filament/Pages/Pos.php`, `app/Http/Controllers/{PosSaleSyncController,PosUpdatesController,CancelledCartController}.php`, `app/Services/Pos/*`, `app/Services/{HeldSaleService,PosSettings,TAAutoMarkingService}.php`, `app/Services/Returns/PosExchange.php`, `app/Services/Concerns/ReadsSaleCatalogue.php`, queued-sale resources, command and schedule, `app/Livewire/QuickCustomerCreate.php`, quick-customer view.
Left to **W6c** (tills): till and session resources, pages, widgets and exporters, `TillSessionPrintController`, `PosSessionService`, `TillHistoryService`, `TillCash`, `TillFilter`, `ThermalReceipt`, `resources/views/filament/pages/{till-details,till-close-summary}.blade.php`, `filament/infolists/till-*`, T.A. invoice pages.
