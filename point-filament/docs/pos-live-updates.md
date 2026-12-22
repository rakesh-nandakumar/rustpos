# Keeping open tills current

A till does not need a reload to see a change made somewhere else. A confirmed GRN, a stock adjustment, a price, a discount, a deal, a new or renamed product, a customer, a sale put on hold at another till or a changed setting is on every open till of the branch within about five seconds.

## What the cashier sees

- The product list, stock and prices change in place. Nothing closes and nothing they typed is lost.
- Lines already on the bill take the new price, and a notice says what moved. A price the cashier typed and a quotation's price stay.
- Nothing changes while a payment is open. The till catches up when it closes.
- "Loading products…" shows only the first time a till is opened on a device, or on a very slow connection. Items scanned in that moment are added once the products are there.

Employee commission, the checkout keypad and the TA option change the layout itself, so turning one on or off still needs a reload.

## How it works

The catalogue is not part of the page. The browser keeps it (IndexedDB, one copy per workspace and branch) and asks `POST pos/updates` what changed since its last answer:

| When | How often |
| --- | --- |
| Till in use | every 5 seconds |
| Untouched for 10 minutes | every 30 seconds |
| Cashier comes back to the till or its tab | at once |
| Tab hidden, payment open, offline | not at all |

Scanning and searching read what is in memory and never wait for an answer. Asking does not keep an unattended till signed in.

## In the code

- `App\Services\Pos\TerminalChanges` finds what changed, by `updated_at`. **Code that writes products, lots, stock or prices with a raw query must set `updated_at`**, or open tills only see it when their copy is renewed (after a migration, a deployment that changes pricing code, or 12 hours).
- `App\Filament\Pages\Pos::terminalUpdates()` builds the answer; `LIVE` lists the page data that is sent again when it changes. Add new page data there if it can change while a till is open.
- `resources/views/filament/pos/catalog-store.blade.php` keeps the copy, and `catalog-methods.blade.php` puts changes on screen.
- The copy in the browser holds what the page used to hold, cost prices included, and stays on the device after signing out.
