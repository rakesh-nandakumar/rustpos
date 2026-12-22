# Till closing

Closing a till is one step, with or without TA, and no particular person has
to do it: whoever has the till open closes it from the POS (with the Till
management approval password where the business asks for one). When approval
passwords are enabled, only a Till management password assigned to that active
till can open or close it; an Administrator password is not accepted. The POS
then asks for the next opening of the same till.

Counting the drawer is optional, for everyone, including a cashier who cannot
see the expected balance. A blank count closes the till on the expected
balance (no variance, no reason asked). Any problem with closing (a wrong
password, sales still being posted, a count that needs a reason) is shown in
the Close Till dialog itself, not behind it on the POS.

Cash and stock withdrawals from the till accept either a Till management or
Administrator password assigned to that till. Configure password assignments
per active till in Administration → Approval Passwords.

In workspaces with TA enabled:

- A TA user counts the cash as they see the drawer, normal invoices only. The
  TA cash the drawer holds besides is added back when the till closes, so the
  session records the real drawer. The next opening stores and carries forward
  the normal-invoice cash only; archived cash does not accumulate in later
  opening balances.
- Everyone else counts the physical drawer against the real expected balance.
- Till Details can also close an open till.

On a steady cash float (Master Control → POS → "Steady cash float", off by
default), the next opening does not carry the closing balance forward:

- The Open Till dialog fills in the amount the till was last opened with, as a
  suggestion, and is never sent the closing balance.
- The amount can be changed, with a reason. The reason is kept as the session's
  opening note (Till History, the till reports, the audit log), and the changed
  amount is what the next day suggests.
- No TA cash is carried into the opening, for TA users or anyone else.
- Closing from the POS only asks to confirm (plus the Till management password
  where the business uses one). There is no cash count, no figures, and no till
  summary afterwards. The session is recorded as closed on its expected
  balance, so cash taken out of the drawer is not recorded; Till History and
  the reports keep the shift's sales. Closing from Till Details is unchanged.

VISVAM TRADERS is switched on by `php artisan migrate:tenant visvam-traders`.

Tills that an earlier two-step close (cashier shift first, manager later) left
waiting for a manager are finished as soon as the POS opens on them, using the
count the cashier entered, and the POS asks for the next opening.

## Sales the server could not post

A till rings a sale up instantly and sends it a moment later. When the server
refuses one, it no longer waits for a manager if the only trouble is that the
books were out of step with what happened at the till. The server posts it
itself (`QueuedSaleAutoResolver`) at three moments: when the sale is refused,
when the Close Till dialog opens, and when the till closes. So the drawer is
counted against its invoices, and only a sale a manager really has to decide is
left in Sale Sync Issues. The Close Till dialog itself does not list them.

Posted automatically:

- **No stock, short stock, or no lot at the branch.** The missing quantity is
  added as an audited stock adjustment ("Offline sale sync correction"); a
  product never received at the branch gets a lot opened for it, priced from
  the item master, else at the price the customer paid.
- **The lot the till sold from is gone.** The sale is posted from the next lot.
- **A price that moved since the till loaded.** The invoice comes to the total
  on the receipt. A receipt above the system price is always honoured (the
  extra cash is noted for refund). A receipt below it is honoured up to 10 %
  of the system total (`QueuedSaleAutoResolver::PRICE_GAP_LIMIT`); a bigger gap
  is not drift and goes to a manager, because the server re-pricing a sale is
  what stops a till posting any total it likes.

Still waiting for a manager in Sale Sync Issues: a discount beyond the
cashier's limit, a lot sold out of order where the business insists on the
next one, a voucher, loyalty points or credit note that no longer holds, a
customer over their credit limit, a serial number gone, a product, cashier or
payment method switched off, and a sale that arrives after its shift closed.

Every automatic sale shows as Resolved with no manager against it, with
`resolution.automatic` on its row and a `queued_sale.auto_resolved` audit entry
that names the stock adjustments it made. Set `POS_AUTO_RESOLVE_SYNC_ISSUES=false`
(`config/pos.php`) to send every refused sale to the managers again.
