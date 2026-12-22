# Pricing and discount control

This all applies to workspaces whose Cost Price is **calculated** (Master Control → Inventory → Cost Price on GRNs; the default). A workspace set to **entered** keeps the system as it was before: the cost is entered on the GRN, and none of what follows exists for it (see [Calculated or entered](#calculated-or-entered)).

Each product has prices per supplier: the Supplier Price, the Selling Price and the most a cashier may take off it. Each GRN works out what the goods really cost. Each lot carries three price levels, and the POS till holds cashiers to them. A cashier may discount on their own down to a limit. Below that they need a code from a manager, and nothing is sold below cost plus markup. GRN entry, discounts and free goods are described in [grn-discounts.md](grn-discounts.md).

## Terms

| Term | What it is | Where it is set |
| --- | --- | --- |
| **Supplier Price** | What a supplier charges per unit, before any discount. | The product's supplier prices; each GRN line. |
| **Cost Price** | What a unit received really costs: the Supplier Price less every discount, spread over every unit received, free goods included. | Calculated on the GRN. Never typed. |
| **Selling Price** | What the customer is asked to pay. | The product's supplier prices; each GRN line; the lot. |
| **Max. Cashier Discount** | The most a cashier may take off the Selling Price on their own, entered as a fixed amount or a percentage. Required with each supplier's Selling Price (0 for none). | The product's supplier prices. |
| **Cashier Discount Limit** | The lowest price a cashier may give on their own: Selling Price minus a fixed discount, or minus the percentage of the Selling Price. | Worked out on the product's supplier prices; each GRN line; the lot. Default when none is given: a share of the room between Selling and Minimum. |
| **Minimum Selling Price** | Cost Price + the product's markup, or the price entered for it. A product with no markup counts as 0%, so its minimum is the Cost Price. Nothing is sold below it, with or without a code. | Each GRN line; the lot. Left blank: worked out from the cost and markup. |
| **Discount Authorization Code** | An 8-digit code a manager generates so a cashier can go below the Cashier Discount Limit, down to the Minimum Selling Price. | Point of Sale → Discount Authorization Codes. |
| **Approval Password** | A person's own 4-digit password, entered to approve what someone may not do alone. Its category decides what it approves. At the till it can be entered instead of a code, is not used up, and records who approved. | Administration → Approval Passwords. |

These replace the working names *final price* (Selling Price), *discount margin* (Cashier Discount Limit), *maximum discountable price* (Minimum Selling Price) and *discount passwords* (Discount Authorization Codes). In receipt entry, the old "Cost Price" input is now the **Supplier Price**. **Cost Price** now always means the calculated cost.

## Supplier prices

A product has **at most one supplier**: the **Supplier** field under Details on the product form (Item Master, create and edit). It is optional, since not every business records suppliers. If the same goods are bought from two suppliers, they are entered as two products, one for each supplier.

That one supplier's prices for the product are a single row, entered on the supplier's **Products** tab (**Prices**, below) or filled in by a GRN from it. The product form has no price list of its own. The row has these columns:

| Column | |
| --- | --- |
| Supplier Price | What the supplier charges per unit, before any discount. Optional. |
| Selling Price | What the product sells for. Optional. |
| Max. Cashier Discount | The most a cashier may take off that Selling Price without a code, as a fixed amount or percentage. Required with a Selling Price; 0 for none. |
| Cashier Discount Limit | Selling Price minus the fixed discount, or minus the percentage discount, worked out as it is typed. Not entered. |

A row left blank is no prices. A product with no supplier has none; choosing another supplier takes the prices along to it. At the till, a cashier may discount on their own down to the Cashier Discount Limit. Below it they need a Discount Authorization Code, down to the Minimum Selling Price. Below that nothing is sold.

Saving the product changes its supplier prices only when its Default prices for GRN (below) are changed. Each change is audited as `product.supplier_prices_updated`. While purchase costs are hidden (Master Control → Inventory → Purchase cost tracking: disabled), the Supplier Price is neither shown, sent to the browser nor changed.

Refused: a Selling Price without a Max. Cashier Discount, a discount without a Selling Price, a discount above its Selling Price, a negative or non-numeric amount, and a supplier from another workspace.

## Default prices for GRN on the product

Added 2026-12-12. Item Master (create and edit) has a **Default prices for GRN** section, below Pricing & lots, for calculated costs:

| Field | |
| --- | --- |
| Default Supplier Price | What the supplier charges per unit, before any discount. Hidden while purchase costs are hidden. |
| Default Selling Price (Final Selling Price) | What the customer is asked to pay. |
| Maximum Discount | The most a cashier may take off the Final Selling Price on their own, a fixed amount or a percentage. Blank with a Selling Price counts as 0. |

- **Automatic calculation.** On the product, typing a Supplier Price (or changing the Markup Percentage) sets the Final Selling Price to Supplier Price + markup, while the price is still the calculated one; typed over, it stays. The Cashier Discount Limit (Selling Price - Maximum Discount) shows beneath. On a GRN line, a new Supplier Price does the same to a Selling Price that was filled in from the product, and the line's limit follows it, keeping the discount. A product with no markup never has a price made up for it.
- **GRN pre-fill.** A new line starts from the product's defaults, with or without a supplier on the GRN, and every value stays editable. They come first, then the supplier's prices, then the last receipt.
- **After a confirmed GRN** the product's Default Supplier Price and Default Selling Price become what that line was received at, so the next GRN starts there. The Maximum Discount is never changed by a GRN. A product whose discount was never set keeps using the newest lot's own limit.
- **Supplier row.** The defaults are also written to the product's supplier's price row (which the till reads for the Max. Cashier Discount), and prices changed on the supplier's Products tab update the product's defaults. A GRN keeps an existing row in step but never starts one.
- Entered costs: the section is hidden and a GRN leaves the defaults alone.

Migration `2026_12_12_000001_add_default_pricing_to_products` adds `products.default_supplier_price`, `default_selling_price`, `max_discount` and `max_discount_type`, and fills existing products (VISVAM TRADERS among them) from their supplier prices (where the catalogue import put cost, selling price and max discount), then the newest confirmed GRN's Supplier Price, then the newest lot's selling price and the discount its limit leaves. It never overwrites a value already set, and leaves blank what has no source.

## Cost hint in keyboard billing

Keyboard billing shows the highlighted product's Cost Price in a compact highlight above its shortcut bar. Before the item is added, it previews the next lot to sell; on the bill, it follows the selected line's lot. Non-batch products use the current branch pool's weighted average. It is visible to anyone with POS access. When purchase cost tracking is disabled or no cost is recorded, the hint says so. This display does not affect checkout pricing or cost accounting.

### A supplier's products

Master Data → Suppliers → a supplier → **Products** lists every product bought from it, with its supplier prices. On the edit page:

- **Add products**: pick products one by one, or every product in a department, main category or sub category. A product that already has another supplier is left with it unless "Move them here" is on.
- **Prices**: edit one product's supplier prices.
- **Move**: give a product (or the selected ones) to another supplier. Its prices go with it.
- **Take off**: the product stays, with no supplier and no supplier prices.

Migration `2026_12_06_000001_one_supplier_per_product` gave each existing product its supplier: for VISVAM TRADERS the supplier each item came with in the data set; otherwise the one supplier with prices on it (with several, the one it was last received from, else the first priced; the others' prices are dropped and the products listed in the log, to be split by hand); otherwise the one supplier that had picked it on its own. It then dropped the old "What this supplier handles" category picks.

### Where the supplier is used

- **GRN**: with a supplier chosen, the products offered (search, scan, the browser catalogue) are that supplier's and those with no supplier. Another supplier's product is refused by name, on the form and again when the GRN is saved.
- **Opening stock** on a new product is received from the product's supplier, against their account, like a GRN.
- **Purchase order**: the product picker offers the supplier's products and those with no supplier.
- **Return to supplier**: products received from the supplier, or whose supplier it is.
- **AI order recommendations**: for a supplier, its own products and the unassigned ones bought or ordered from it; with no supplier, each product's own supplier (else its last) sets the lead time.
- **Stock & reorder report**: Supplier filter and Supplier grouping use the product's supplier.

## Pre-filling a GRN

Choosing the supplier and a product fills the line in from that supplier's prices on the product. Every value stays editable:

- **Supplier Price**: the supplier's. Else what was last charged on a confirmed GRN at the branch, this supplier's charge before anyone else's. Else the newest lot's cost. A lot's cost is after discounts, so it is only the last resort.
- **Selling Price and Cashier Discount Limit**: the supplier's Selling Price, with Selling Price - Max. Cashier Discount as the limit. Else the newest lot's, taken together, never one from each.
- On the GRN screen, changing a line's Selling Price moves the filled-in limit with it, keeping the supplier's discount. Once the limit itself is typed over, it stays as typed.
- A purchase order line keeps the price ordered; the supplier's prices fill in the rest.

## Cost Price

See [grn-discounts.md](grn-discounts.md#entry-and-calculation). In short:

1. Supplier Price × charged units.
2. Less the unit and line discounts, in order.
3. Less the line's share of the bill discounts.
4. Spread over every unit received, free goods last: over the same item, or across the whole bill.

Master Control → Inventory → **Cost Price on GRNs**:

- **Cost Price**: *Calculated* (default) or *Entered*. See [Calculated or entered](#calculated-or-entered).
- **Free goods are spread** (calculated costs only): *Over the same item* (default) or *Across the whole bill*. This is where a new GRN starts; each GRN can choose.

### Calculated or entered

*Calculated* is everything on this page. *Entered* is the system as it was before any of it, for businesses that enter their costs on the GRN:

- The GRN screen is the original one: a **Cost Price** column (the price before supplier discounts), discounts and free goods as before, no Supplier Price, Minimum Selling Price, Cashier Discount Limit, cost breakdown or free goods choice. Free goods always stay on their own item.
- A new line fills in from the product's newest lot, as before, never from the product's supplier prices.
- The confirmed GRN shows its original layout. No price levels are stored on the receipt or its lots.
- The product form has no cost breakdowns, Cashier Discount Limit or Minimum Selling Price; lots are priced with Cost Price and Selling Price only. Supplier prices already saved are kept, unused, for if the workspace switches back.
- The till is held only to the role's discount permissions: no limits, no codes, and Discount Authorization Codes leaves the menu. Master Control → POS → Discount limits is greyed out. The exception is the Last Price, below.

Switching a workspace changes what new receipts and sales do; receipts already confirmed keep what they were confirmed with.

#### Last Price (entered costs)

Added 2026-12-01. A business with entered costs can hold its cashiers to a **Last Price**: the lowest price a cashier may sell an item at on their own. It is the lot's Cashier Discount Limit (`stock_batches.discount_limit_price`, no new column) under the business's own name for it.

- **Where it applies.** Only where the business uses approval passwords (Master Control → POS → Approval passwords), with Discount limits on, which it is by default. Going below the Last Price is what a password approves, so a business without them sells exactly as before. `PriceSettings::lastPrices()` says whether it applies.
- **Entering it.** On the product's lots (Last Price, Max. Cashier Discount) and on the GRN line (Last price / max. discount). Either can be typed: Max. Cashier Discount = Selling Price − Last Price, and only the Last Price is kept. A Last Price above the Selling Price is refused.
- **Not entered.** It is the Selling Price itself, whether or not a cost was entered, so any discount needs a password (or a code).
- **On the next GRN.** The line fills in from the newest lot as before, now with its Last Price as the Max. Cashier Discount it leaves. A new Selling Price keeps the same discount, until the Last Price is typed over.
- **At the till.** A cashier may discount down to the Last Price. Below it the till asks for an approval password or a discount authorization code. Nothing is worked out from the cost: there is no Minimum Selling Price, so an approval allows any price. Nothing is taken off by itself either, since the Max. Cashier Discount on scan belongs to supplier price lists. Stock made at the till takes a Last Price entered for the stock beside it, if any.

The GRN shows the breakdown live while it is entered, and on the confirmed GRN. The product shows it for its five latest receipts. Hidden purchase costs hide the breakdown too.

## Price levels

For each lot:

- **Minimum Selling Price**: the minimum entered on the GRN line (and so on the lot), or on the lot itself. It is for a floor of the business's own (below the cost, say), and it applies whether the cost is known or not. Left blank, it is Cost Price × (1 + markup ÷ 100), to the cent, with no markup on the product counting as 0%, so the Cost Price itself. It is worked out live and never stored on the lot, so correcting a cost or a markup is all it takes. A batch-tracked lot uses its own cost. A unified (non-batch) pool uses the weighted average cost of its stock at the branch, exactly as a sale of it is costed. A pool holding any stock of unknown cost has no worked-out minimum. The GRN line keeps the minimum it had when received, for the record, and whether it was entered.
- **Cashier Discount Limit**: the limit entered on the GRN line (and so on the lot), or on the lot itself. Without one, it is Selling Price − share × (Selling Price − Minimum Selling Price). The share is set in Master Control → POS → Discount limits and defaults to 50%. At 50%, goods selling at 150 with a minimum of 120 have a limit of 135.
- Levels must be entered in order: Minimum ≤ Cashier Discount Limit ≤ Selling. A GRN line is refused otherwise, on the form and on confirm: a minimum or a limit above the Selling Price, a limit below the minimum, or a Selling Price below cost + markup. To sell below cost + markup, enter a lower Minimum Selling Price on the line. A minimum entered below the Cost Price is allowed, with a warning that the goods could be sold at a loss. Editing a lot holds its entered minimum and limit to the same order.
- Once resolved, levels are always ordered. A limit entered above a price that has since dropped, or below a cost that has since risen, is held inside the two. Goods already priced below their minimum have nothing left to give.
- **Not restricted**: goods with no known cost (or with purchase costs hidden), no limit and no entered minimum. Goods with a limit but no entered minimum and no known cost have no minimum. A code then allows any price below the limit. No markup on the product no longer means unrestricted: it counts as 0%, so the goods are held to their cost (changed 2026-11-28).

## At the till

Held to the levels, at the till only:

- a manual line discount (fixed per unit or a percentage),
- a manual unit price change ("This batch only", "Choose batches", and a new batch made at the till),
- the manual bill discount. A bill discount has no item of its own, so the share of it that falls on governed goods (by value) must fit the room those goods still have between them. Goods with no levels, bundles and unlisted items take their own share and no more.

Not held, because they are set up by whoever may set them up: deals, *Spend & Save* rules, bundle prices, vouchers and loyalty points. A manual discount on top of a deal starts from the price the deal left. Sales orders, back-office invoices and quotations are not held either; their own discount permissions apply.

What happens:

- **When an item is scanned or picked**: its **Max. Cashier Discount** is already taken off the line, as a fixed amount per unit (see [The Max. Cashier Discount at the till](#the-max-cashier-discount-at-the-till)).
- **Down to the limit**: given at once. The cashier may reduce the discount, or remove it, without a password. The discount pop-overs and the keyboard layout's bill discount say how much may be given without a password.
- **Below the limit**: the terminal asks for an approval password or a code before the discount is given. The password is checked like a code, and nothing is spent (see [Approval passwords](#approval-passwords)). The server checks the code against the cart there and then, without spending it. Checkout checks it again with the code's row locked, and spends one use in the transaction that creates the invoice. A code accepted for a sale covers the rest of that sale. A discount already on a resumed sale is asked about when it is rung up.
- **Below the Minimum Selling Price**: refused, code or no code. Only a cashier holding a valid code is told what the minimum is. Everyone else hears that no code can allow it.
- **Lowering a lot's price at the till** keeps the limit it had. Otherwise a cashier could walk a price down to its minimum one sale at a time. Raising a price works the limit out afresh, and a limit that was entered stays.
- **A batch made at the till** cannot be priced below the product's current limit at the branch (the lowest of its stocked lots), unless the user may issue codes (`pos_discount_codes.create`). The new lot inherits that limit, and the lowest Minimum Selling Price entered for those lots, if any (at most its own price).
- **Exchange / fix**: the corrected sale keeps the code of the sale it replaces, without spending it again, as long as it goes no further below the limits in total. Otherwise it needs a new code.
- **Instant / offline sales**: a sale that needs a code is always posted online. A queued sale that reaches the server below the limit (from a terminal still on an older version, say) parks in Sale Sync Issues as *Below discount limit*. A manager can post it with *skip discount permissions*, the existing approval for discounts the cashier had no right to, or void it.
- The terminal is sent each lot's limit (`limit_price`) and never the minimum or the cost.

Master Control → POS → **Discount limits**: *Hold cashiers to their discount limit* (on by default) and *Cashier share of the discount room* (50%). Switched off, only the role's discount permissions apply and the codes screen leaves the menu.

### The Max. Cashier Discount at the till

The amount taken off is the product's Max. Cashier Discount for the supplier the lot was received from (the lot's GRN). A percentage is worked out on the lot's Selling Price.

- It is never more than the room down to the lot's Cashier Discount Limit, so ringing an item up never needs a password by itself.
- A lot with no GRN (made at the till, or opening stock) takes the product's discount only when exactly one supplier has one.
- Not on top of a deal: a product with a deal is rung up at the deal's price, and the cashier may discount it manually as before.
- Moving a line to another lot takes that lot's discount, unless the cashier has changed it. Lowering the unit price by hand reduces the discount so the line stays at the limit, so the price change alone needs no password. Raising it keeps the discount.
- A cashier without the line-discount permission (`pos.line_discount`) still sells with it: checkout allows a line discount up to the lot's Max. Cashier Discount without the permission. Changing it needs the permission.
- Nothing is taken off while the till is not held to discount limits (entered costs, or limits switched off).

The terminal is sent each lot's `max_discount` (the amount per unit) next to `limit_price`. The server works it out in `App\Services\CashierMaxDiscount`.

## Approval passwords

Administration → **Approval Passwords** holds each person's own passwords for approving what others may not do alone. Every password belongs to one user, so every approval is recorded against the person whose password was entered.

Each password has a **category**, which decides what it approves:

| Category | Approves |
| --- | --- |
| **Administrator** | Anything that asks for a password, except opening or closing a till. |
| **Discount approval** | Giving more than an item's Max. Cashier Discount at the till, never below the Minimum Selling Price. |
| **Price change approval** | Changing a product unit price at the till. |
| **Return approval** | Returns and cash back on an exchange at the till. |
| **Till management** | Opening or closing assigned tills, and cash or stock withdrawals from an assigned till. |

A person may hold one password of each category. Set each password's **Active tills** assignment in Administration → Approval Passwords; a password works only at the tills selected for it. Only active tills available to the administrator are offered. Existing passwords are assigned to the active tills when this setting is introduced. To add a place that is not tied to a till, add it to `purposes()`, list it under the categories that should approve it, and call `approverFor()` where the password is entered. Administrator passwords cover every new place automatically, except the exclusive Till management open/close purpose.

At the till, the cashier (or the approver) enters the password in the same box as an authorization code:

- The password is looked up to find whose it is. A password of a category that does not approve this is refused ("That password cannot approve this"). So is one whose holder is no longer an active user.
- It still cannot take a price below the Minimum Selling Price.
- The terminal shows "Discount approved by <name>" for the rest of the sale. The password is held in memory only, like a code.
- Wrong entries count towards the same lockout as wrong codes: six in five minutes. A cashier locked out cannot use a password either.
- A password is not used up. Till-specific approvals are limited to its assigned active tills. It does not carry over to an Exchange / Fix: the corrected sale asks again.
- Each use is audited as `approval_password.used`. The entry is written by the cashier and names the holder (`holder`, `holder_id`), the category, the invoice, the amount below the limit and each item's prices. The password's **Last used** column is updated. There is no separate uses table; the audit log is the record.

Managing passwords:

- *Create password* picks the person (active users), category, active tills and password, entered twice. *Set active tills*, *Change password* and *Remove* act on one row. Each change is audited with the holder and category.
- Exactly 4 digits, so they can be keyed on the till's number pad. Existing passwords longer than 4 digits must be changed before they can be used.
- Passwords must be unique within their category; the same digits may be reused in another category. A clash is refused with "That password cannot be used. Choose another", without saying whose it is.
- Kept as an HMAC-SHA256 of the workspace and the password, keyed with the application key, like authorization codes, so it can be looked up. It cannot be shown again. Rotating `APP_KEY`, or moving the workspace to another installation, leaves every password unusable: set them again.

Permissions (module `approval_passwords`): `access` (see who holds which password), `create`, `edit` (change a password) and `delete` (remove one). Every workspace limited to a list of modules is entitled to it; one with no list may use everything already. The migration grants all four to every role that already has `pos_discount_codes.create`, and the system **Manager** role has them. Who may create an Administrator password is not limited beyond `create`.

## Discount authorization codes

Point of Sale → **Discount Authorization Codes** lists the codes issued, their status (Active, Used, Expired, Cancelled), uses, limits and who issued them. *Generate code* asks for:

- **Works until**: 15 minutes, 1 hour, 4 hours, the end of today (default), 24 hours, 7 days, a date and time, or until used or cancelled.
- **Number of sales** one code may be used on (default 1).
- **How many codes** (up to 50).
- **Branch**: any branch, or one. Someone limited to some branches must choose one of theirs.
- **Cashier** and **Product**, optional. A product code covers only that product's lines, never a bill discount.
- **What it is for.**

The codes appear once, in a notification that stays until dismissed. *Show code* shows a usable code again; *Cancel code* stops it at once; *Uses* lists each sale it was spent on: invoice, cashier, branch, and each item's selling, limit, minimum and sold-at price.

Security:

- A code is 8 digits, never starting with 0, unique within the workspace. It is stored encrypted with the application key, so it can be shown again, and as an HMAC-SHA256 of the workspace and code, keyed with the application key, to look it up. The plain code is never stored, logged or sent to anyone but whoever generated or showed it.
- Rotating `APP_KEY`, or moving a workspace's data into another workspace or installation, leaves its codes unusable; on another installation they cannot be shown either. Codes are short-lived: cancel and reissue them.
- A code is checked for its workspace, status, branch, cashier and product.
- After six wrong codes, a cashier cannot use any code until five minutes have passed since the first of them. A right code in between does not reset the count, so one good code cannot buy more guesses.
- Audited: `discount_code.generated`, `.revealed`, `.revoked`, `.rejected` (every wrong code) and `.used`.

Permissions (module `pos_discount_codes`): `access` (see codes and uses, never the code itself), `create` (generate, which is to approve going below the limit), `reveal` (show a code again), `revoke` (cancel one). The system **Manager** role includes all four. New workspaces get it that way. Existing workspaces get it when the system roles are next re-applied: `php artisan menu:sync`, or GET `/migrate/menu`. The migration alone grants them to no role. Custom roles are never changed; assign the permissions in User Management → Roles.

## Data

- `products`: `default_supplier_price`, `default_selling_price`, `max_discount`, `max_discount_type` (the product's default prices, above).
- `product_suppliers`: each supplier's `supplier_price`, `sale_price` and `max_discount` for a product.
- `grns.free_goods_allocation`.
- `grn_items`: `calculated_unit_cost`, `cost_total`, `markup_percentage`, `min_sale_price`, `discount_limit_price` (and `cost_override`, which is no longer filled in).
- `grn_items.min_sale_price_entered`: whether the line's `min_sale_price` was entered or worked out.
- `stock_batches.discount_limit_price` and `stock_batches.min_sale_price` (the entered minimum; null for cost + markup): copied with transfers between branches.
- `discount_authorizations` and `discount_authorization_uses`.
- `tenant_settings`: `inventory_cost_price_mode`, `inventory_free_goods_allocation`, `pos_discount_limits_enabled`, `pos_cashier_discount_share`.
- `approval_passwords`: `user_id`, `category`, `password_hash` (keyed hash), `last_used_at`, `set_by`. One per person and category; no duplicate password within a category.
- `approval_password_tills`: each password's active till assignments.
- Tenant data purge offers *Discount authorization codes* under Sales. Business database transfers carry all of these with their relationships.

## Deployment

1. `php artisan migrate --force`. It runs `2026_11_26_000000` to `000005`:
   - `000000` adds `products.department_id` and the audit columns of `departments`. The product form already requires both, so no product or department could be saved without them. It is guarded, so a server that was given them by hand is left as it is, and it fills a product's department in from its main category.
   - `000005` registers the menu and the four permissions, and entitles them to workspaces that sell at a till. It grants them to no role.
   - `000006` turns the retired *Calculated, can be changed* choice into *Calculated*.
   - `2026_11_27_100000` adds the entered Minimum Selling Price: `grn_items.min_sale_price_entered` and `stock_batches.min_sale_price`. Existing receipts and lots keep cost + markup.
   - `2026_11_27_110000` added `products.default_supplier_id` (a short-lived default supplier); `2026_11_27_130000` drops it again.
   - `2026_11_27_160000` creates `approval_passwords`, registers the Approval Passwords menu and its four permissions, entitles every workspace that is limited to a list of modules (a workspace with no list may use everything already), and grants them to roles holding `pos_discount_codes.create`.
   - `2026_11_27_170000` upgrades a database that ran the first version of `160000` (one password per place, pushed in commit 64d3517): it rebuilds `approval_passwords` empty in the per-person shape, so those passwords must be set again per person. It also removes the approval-password entitlement rows that version gave to workspaces with no list, which had limited them to that menu alone. Elsewhere it changes nothing.
   - `2026_11_27_130000` adds `product_suppliers.max_discount`. A Cashier Discount Limit already saved there becomes the discount it stood for (Selling Price - limit), and `discount_limit_price` is dropped. A supplier with a Selling Price but no limit gets no discount, so the product form asks for one the next time that product is saved.
2. `php artisan menu:sync` (or GET `/migrate/menu`) as after any menu change. This gives each workspace's system Manager role the code permissions. Assign them to any custom role that approves discounts.
3. For each workspace, choose Master Control → Inventory → Cost Price on GRNs: *Entered* for a business that should keep working as before, *Calculated* for the rest. Then review → POS → Discount limits. Limits are on by default and restrict every item with a known cost, a limit or an entered minimum (no markup counts as 0%).
4. Build the assets as usual (`npm run build`).

## Tests

```powershell
php vendor/bin/pest tests/Feature/Inventory/SupplierPricingTest.php
php vendor/bin/pest tests/Feature/Pos/DiscountLimitTest.php
php vendor/bin/pest tests/Feature/Filament/DiscountAuthorizationResourceTest.php
php vendor/bin/pest tests/Feature/Pos/ApprovalPasswordTest.php
node --test tests/JavaScript/pos-discount-limits.test.mjs tests/JavaScript/grn-editor.test.mjs
```

The JavaScript tests run PHP (it must be on the `PATH`). They hold the terminal's limit checks and the GRN preview to the server's on generated carts and receipts.
