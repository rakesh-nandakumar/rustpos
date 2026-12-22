# Cheque Writer

Cheque Writer prints a cheque onto the bank's own pre-printed leaf and keeps a register of what was printed. It moves no money: supplier payments are still recorded under Purchasing → Supply Payments, and a cheque written here does not touch a supplier's balance.

It has three pages, in their own **Cheque Writer** group in the sidebar:

- **Write Cheque**: the form, modelled on the old "Soft Cheque Writer" desktop program. Bank, account number, branch, last print number, date, "year in four numbers", pay, Rs., amount in words, cheque number, cheque details, and the ticks Account Pay Only, Cross Cheque and Company Seal.
- **Cheque Details**: every cheque written, with filters (bank, account, status, date), the issued total, CSV/JSON/PDF export, reprint and cancel.
- **Bank Accounts**: the accounts cheques are drawn on, with the last cheque number used, how the printer takes the leaf and any nudges.

"Cheque Deposit" from the old program is not built. The old program's Reports are Cheque Details with its filters, issued total and export.

## Writing a cheque

Choosing a bank redraws the preview at once, in the browser, with that bank's layout: where its date boxes, pay line, three lines for the words and amount box sit. Nothing waits on the server. Black on the preview is what will be printed; grey is what the leaf already has.

The amount is typed in figures and written out in words as it is typed ("One Million Two Hundred Fifty Thousand and Cents Fifty Only"). The words use millions, not lakhs, to agree with the comma grouping of the figures. The server writes the words again when it saves, so what is kept is what the server worked out. `tests/JavaScript/cheque-writer.test.mjs` checks that the screen and the server give the same words for 170 amounts.

Enter moves down the form and prints from the last box. Pressing Print Cheque saves the cheque and then sends the sheet to the printer from a hidden frame, so the page stays put and the form is ready for the next cheque, numbered one higher.

- A cheque number is used once per account. Cancelling a cheque frees its number again.
- "Year in four numbers" is for leaves that do not have "20" printed in the year boxes. Each account remembers which kind its leaf is; most banks print the "20".
- A cheque is printed once for whoever wrote it. Printing it again needs the **reprint** permission, and a cancelled cheque cannot be printed.
- Cheque details are for your own record and are never printed.

## Banks

All 24 licensed commercial banks (the ones that clear cheques through CITS) and the 6 licensed specialised banks, as in the Central Bank's list at 31.12.2025, plus "Other bank" for which the name is typed in. Specialised banks are listed so an account can be kept; they do not normally issue cheque books.

Every leaf follows the CITS standard: 7 × 3½ inches (177.8 × 88.9 mm), eight date boxes, three lines for the words, one amount box. Each bank places those a few millimetres differently, and Union Bank's words sit a whole line lower.

The positions in `App\Support\Cheque\SriLankanBanks` were measured off a specimen leaf for **Amana, Bank of Ceylon, Cargills, Citibank, Commercial, DFCC, HNB, HSBC, NDB, Nations Trust, Pan Asia, People's, Public, Sampath, Seylan, Standard Chartered and Union**. The other banks use a standard layout (the median of those measured) and the page says so when one is chosen.

The specimens are scans of leaves that may since have been reprinted, and printers feed differently. So **every account needs one test print on plain paper held against a real leaf**, and the nudges in Printer setup adjusted if it is off. Union Bank's scan was possibly stretched, so check that one especially.

## Printing

Printer setup (Bank Accounts → Edit, or the button on Write Cheque) is saved per account:

- **How the cheque goes in**: cheque-size paper long or short edge first, or an A4 sheet fed turned or flat, centred or against the left. Each setting makes the page the size the printer is told about, so the print window needs no resizing.
- **Move everything** right/down by a number of millimetres, and **move one part only** (date, pay, words, amount).
- **Save and test print** prints the leaf outline and the bank's own wording in grey on plain paper, with the cheque's fields on it.

In the print window choose Actual size / 100%, margins None, and turn off headers and footers. "How to insert the cheque" on the page shows the leaf going in for the feed chosen.

The drawing is one SVG in millimetres, made by one routine in `resources/js/cheque-writer.js` for the preview and the print, so the two agree.

## Permissions

| Module | Actions |
| --- | --- |
| `cheque_writer` (Write Cheque and Cheque Details) | `access` see the register, `create` write and print once, `reprint`, `cancel`, `export` |
| `cheque_accounts` (Bank Accounts) | `access`, `create`, `edit` (includes Printer setup), `delete` (refused while the account has cheques) |

The migration `2026_12_16_000004_register_cheque_writer_permissions` turns the module on for every tenant:

- A tenant with an entitlement ceiling (`tenant_permissions` rows) gets the cheque permissions added. A tenant with **no** rows is unrestricted already, so none are added; adding only cheque rows would lock it out of everything else.
- Roles and users holding the matching `isms_supplier_payments.*` permission get the matching cheque permission (access → access, create → create and reprint, delete → cancel, export → export; accounts access/create/edit/delete likewise). Full admins need nothing.
- The Manager system role is not granted anything, because it holds no supplier-payment permissions. Give it the cheque permissions from Administration if wanted.

Running the migration again changes nothing.

## Data

`cheque_accounts` and `cheques` belong to a tenant like everything else, and are in the tenant purge (`config/tenancy-purge.php`). A cheque keeps a snapshot of its bank, branch and account number, so an account edited later does not rewrite what was printed.

## Sources

Central Bank of Sri Lanka, list of licensed banks as at 31.12.2025; LankaPay CITS cheque clearing; anybanq.lk for clearing codes.
