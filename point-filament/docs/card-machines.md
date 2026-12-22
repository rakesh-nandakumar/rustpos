# Card Machines

Point of Sale → Card Machines registers the card terminals at each branch and keeps an expected balance for each one, the way a till keeps its expected cash. A card machine has no shift: nothing is opened or closed. Card takings build up on the machine until its batch is settled to the bank, and each settlement takes them off against what was expected.

Each machine has a generated `CM-nnnn` identifier, a name, its branch, the acquiring bank or provider, the terminal ID (TID) and merchant ID (MID) from the slip, notes, an active switch, and a TA-machine switch. A machine belongs to one branch. Inactive machines are not offered at the till but keep their history, and a sale already booked on one can still be corrected. A machine can be deleted only when its expected balance is nil.

## At the till

Turn on **TA machine** when editing a machine to route invoices paid by that terminal to the TA books. When a positive card payment on a TA machine is applied to an invoice, the server marks the invoice automatically. This also applies to a payment corrected after checkout or allocated from Transactions. An invoice with no TA-machine payment stays normal; a split sale using both kinds of machine is marked TA. Existing TA invoice rules keep TA invoices in the TA section and out of normal invoice lists and reports.

While a branch has no active card machine, a card payment is taken exactly as before and nothing more is asked. Once the branch has one, a card tender names the machine it went through: the touch payment sheet shows the branch's machines as buttons, keyboard billing shows a list before the reference (↑ ↓ to choose, Enter to go on), and the sale cannot be completed by card without one. With a single machine it is chosen automatically. The till remembers the machine it used last, as a till usually sits next to its own terminal, but the cashier can change it on any tender. A split payment can put two cards on two different machines.

The server enforces the same rule: a card sale is refused without a machine when the branch has any, and a machine from another branch or a deleted one is refused. A sale rung up offline and posted later is not refused for a missing machine, because the customer has already gone; it is posted without one, and the difference shows when the batch is settled.

Correcting a sale's payment after the fact (the payment dialog on the sale-complete screen) shows the same picker. Moving a card from one machine to another, or from card to cash, takes it off the first machine and puts it on the second. Voiding or deleting a sale takes its card payment back off the machine; restoring the sale puts it back.

A card refund at the till, or a return in the back office refunded by card, names the machine it goes back through and comes off that machine's expected balance, since the acquirer nets refunds off the batch. Deleting the return puts it back.

In the back office, a card payment added to an invoice (Add payment) or a customer payment taken by card (Transactions → New) names its machine the same way, once the branch has one. Editing a payment afterwards keeps its machine in step: a changed amount, a different machine, or a change to another method moves or removes it on the machine's statement. A payment taken before its branch had machines is not put on one just because it is edited. Card advances on sales orders do not name a machine yet; until they do, a card advance shows as a difference at settlement, which is booked with the reason Card Sale Not Rung Through the POS (or an adjustment).

The shift's Z-report (80 mm and A4) lists card takings by machine — sales less refunds, with the number of card payments — under the payment methods.

## Expected balance and the statement

A machine's expected balance is everything booked onto it less everything taken off. It is kept as an append-only ledger; entries are never edited, only offset by later ones:

- **Sale** (in): a card payment on a sale.
- **Reversal** (out): a voided, deleted or corrected sale's card payment coming off.
- **Refund** (out): a card refund. A deleted return writes it back in.
- **Adjustment** (in or out): a correction by hand, with a reason.
- **Settlement** (out): the amount the bank settled.
- **Variance** (in or out): the difference between a settlement and what was expected, when it is written off.

The machine's page shows its details, what is waiting to be settled since the last settlement (brought forward, sales, reversals, refunds, adjustments and the expected figure), the last settlement, a statement with a running balance that can be filtered by entry type and date, and the list of settlements. The Card Machines list shows each machine's expected balance and when it was last settled.

## Settling a batch

Settle when the terminal's batch is closed and the bank's settlement report or statement shows what was paid. Enter the gross amount settled, the batch number, the bank's fee (MDR) if it is known, the bank reference and the settlement date. The fee is recorded for reporting; it does not change the expected balance, because the gross amount is what the terminal took. Each settlement gets a `CMS-YYYYnnnnn` number.

When the amount settled matches the expected balance, the machine is left at nil. When it differs, a reason is required (and a note when the reason is Other):

- Batch Cut-Off / Timing Difference
- Voided or Reversed on the Terminal
- Card Sale Not Rung Through the POS
- Paid on Another Card Machine
- Declined / Failed After the Sale Was Saved
- Bank Adjustment
- Other (specify)

A **surplus** (more settled than expected) is written in as a variance and the machine is left at nil. A **shortfall** is either written off as a variance, leaving the machine at nil, or **carried forward**: left on the machine because it will be in the next batch, which is the usual case for sales made after the terminal's cut-off. A carried-forward amount shows as brought forward on the next settlement. Only a shortfall can be carried; a surplus never is.

## Adjustments

Adjust puts an amount on or takes one off a machine outside a settlement, with a reason and an optional note: a card sale not rung through the POS, one voided on the terminal, one recorded on the wrong machine, a duplicate entry, or the unsettled balance when the machine was first set up. An adjustment cannot take a machine below nil. Use a settlement, not an adjustment, for money the bank has paid.

## Master control

Master control → a tenant → **Card Machines** lists the tenant's terminals next to its Tills, and sets them up the same way: add one (the `CM-nnnn` identifier is issued for the tenant), edit its name, branch, bank, terminal ID, merchant ID, notes, active switch and archive-machine switch, or delete it. The list also shows each machine's expected balance and when it was last settled, and the Branches tab counts the card machines each branch has.

Settling a batch and adjusting a balance stay with the tenant's own users, who hold the settlement slips; master control only reads the balance. A machine that still has an expected balance cannot be deleted from there either. Everything done from master control is recorded in the tenant's audit log with the central admin's email, as for tills.

## Card data

Only the last four digits of a card are ever recorded, as before. The terminal ID and merchant ID are not card data.

## Permissions and deployment

Permissions live under `pos_card_machines`: access, view, create, edit, delete, settle, adjust and export. The deployment migration registers the menu and grants them from the till cash-movement permissions already held: access and view from `pos_cash_movements.access`, export from `pos_cash_movements.export`, and create, edit, settle and adjust from `pos_cash_movements.create`. Delete goes to workspaces only, not to roles, and has to be granted explicitly. The system Manager role gets everything but delete. Taking a card at the till needs nothing new beyond the existing checkout permission. Branch restrictions apply to machines, their statements, settlements and exports. Creating, changing, deleting, settling and adjusting a machine are recorded in the audit log.

Run the normal deployment migrations. They add the `card_machines`, `card_machine_settlements` and `card_machine_movements` tables and a nullable `card_machine_id` on transactions and returns; existing sales and returns are not changed. Card machines are kept when a workspace's transaction data is purged; their ledger and settlements are purged with the till records.
