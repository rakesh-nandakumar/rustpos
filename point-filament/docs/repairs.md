# Repairs

The **Repairs** section is under Sales. It records customer repair jobs against
an existing sales invoice and one of that invoice's product lines. Creating a
repair makes a numbered **Repair Note** in Pending status; it does not create a
refund, return, stock movement, or repair charge. Staff can print the note and
mark the job Completed after the repair is finished.

When creating a repair, staff can find the original invoice by invoice number,
by a sold product with an optional invoice date/time range, or by customer.
After choosing an invoice, they select the product line being brought in.
The printable Repair Note uses the same 80 mm thermal-roll layout as the
invoice bill, with **REPAIR NOTE** as its document heading.

Repair records keep snapshots of the invoice number and product name/SKU so the
printed note remains identifiable if the source invoice or line is later
removed. Tenant and branch scopes apply to invoice selection and repair records.

The `isms_repairs` permission module provides access, view, view-all, create,
complete, and print permissions. The application migrations sync the Repairs
navigation entry, permission catalog, and repair statuses for existing
workspaces. New workspaces receive the statuses through `LookupSeeder`.

If a pending repairs migration encounters an existing `repairs` table, it
checks the columns, indexes and foreign keys before accepting it. An
incompatible or incomplete table stops deployment with details; it is never
dropped or silently marked complete. Rolling back the migration also stops
while repair records exist. Back up the database and investigate schema drift
before making any manual changes.
