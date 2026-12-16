# TDD Payments

Invoices, estimates, bills, payroll, bank reconciliation and reports for The Difference Digital.

## Files

| File | What it is |
|------|------------|
| `index.html` | The whole app. |
| `api.php` | Sign-in, team access and server storage. Optional: without PHP the app saves in the browser instead. |
| `dist/tdd-payments.html` | The claude.ai artifact copy, built from `index.html`. |
| `scripts/build_artifact.py` | Rebuilds the artifact copy after you change `index.html`. |

## Putting it on your server

Upload `index.html` and `api.php` to the same web folder, for example `public_html/pay/`, and open it over **HTTPS**. Your host needs PHP 7.4 or newer (any cPanel host has it). No database is needed.

`api.php` creates a `data/` folder next to it for the books, accounts and activity log. Every file in it starts with a PHP exit line, and the folder gets its own `.htaccess`, so none of it can be read over the web. Back it up with the rest of your site.

It loads two things from the internet: Google Fonts and the jsPDF library from cdnjs, which makes the PDF invoices.

### First sign-in

1. Open the app. It shows **Set up your account**.
2. In cPanel → **File Manager**, open the app folder → `data` → `setup-code.php`, and copy the 10-letter code after `"code":`.
3. Enter the code, your name, email and a password (at least 10 characters). You're now the admin.
4. If this browser already had books saved, the app offers to upload them to the server.

### Giving people access

**Business setup → Team & access**: enter a name and email, choose the access level, then click **Create sign-in link** and send the link (WhatsApp or email). It works once and expires in 7 days.

| Access | Can do |
|--------|--------|
| Admin | Everything, including inviting, changing and removing people |
| Editor | Change the books (e.g. a co-founder) |
| Viewer | Look at everything, change nothing (e.g. an auditor) |

Forgotten password: the admin clicks **Password reset link** next to that person. If the only admin forgets theirs, delete `data/users.php` in File Manager and set up again; the books are kept, but everyone else needs a new invite.

The **Activity log** on Business setup shows who signed in and what they changed. Five wrong passwords in a row lock sign-in from that address for 15 minutes.

### Invoices, quotations and recurring invoices

- **Settings → Invoices & quotations**: logo on or off, accent colour, template (Contemporary, Modern, Classic), default titles, subheadings, footers, notes and terms, payment terms, quotation validity, numbering, column titles and which columns to hide. A live preview sits beside the settings, and PDFs follow the same choices.
- **Recurring invoices**: schedules that repeat weekly, monthly, every 3 months or yearly on a chosen day, starting on a date and ending never, on a date, or after a number of invoices. Due invoices are created when someone with Admin or Editor access opens the app, either as drafts to review or approved.
- **Imports** (CSV, column order doesn't matter):
  - **Products & services → Import**: a CSV, Excel (.xlsx/.xls) or PDF price list. Each item needs a name and a price; description and tax are optional. Items you already have can have their price updated. Excel files are read with SheetJS 0.18.5 from cdnjs, loaded only when you import one.
  - **Customers → Import from CSV**: name, contact, email, phone and address columns. Existing names and emails are skipped.
  - **Invoices → Import invoices**: PDF files (several at once, e.g. downloaded from Wave) or a CSV with one row per invoice, or one row per item with the number repeated. From PDFs the app reads the invoice number, customer, email, dates, items, total and amount due; scanned (photo) PDFs can't be read. Missing customers are added, amounts already paid are recorded as payments, and invoice numbers already in the books are skipped. **Download a template** shows the CSV columns. PDF reading uses pdf.js 3.11.174 from cdnjs, loaded only when you import.

### Bank SMS alerts from your phone

Your Android phone sends each bank alert text straight to `api.php`, and the app turns new ones into transactions for review.

1. **Business setup → Bank SMS alerts → Phone setup → Create phone key.** It shows the URL and a key (shown once).
2. In MacroDroid, set the bank alert macro's **HTTP Request** action to **POST** that URL, with query parameters `key` (the key), `from` (SMS sender) and `msg` (SMS message), URL-encoded.
3. New alerts are checked each time someone with Admin or Editor access opens the app, or with **Check now**.

One-time codes (OTP, verification codes) are dropped by the server and never stored. Alerts already collected elsewhere, such as an old Google Sheet, can be added with **Import alerts from a CSV file**. Making a new phone key stops the old one working.

### Automatic deploys from GitHub

`.github/workflows/deploy-ftp.yml` uploads `index.html` and `api.php` over FTP whenever either changes on GitHub. It never touches `data/`. Add these repository secrets first (**Settings → Secrets and variables → Actions → New repository secret**):

| Secret | Example |
|--------|---------|
| `FTP_SERVER` | `ftp.thedifferencedigital.com` |
| `FTP_USERNAME` | your FTP user |
| `FTP_PASSWORD` | your FTP password |
| `FTP_DIR` | optional: the folder, ending in `/`, e.g. `/public_html/pay/`. Leave it out if the FTP account already opens in the app folder |

To deploy without changing anything, open **Actions → Deploy to server → Run workflow**.

## Versions compared

| | Your server with PHP | Your server without PHP | claude.ai artifact |
|---|---|---|---|
| Where the books are saved | On the server, shared | This browser only | Claude's cloud store, shared |
| Sign-in and roles | Yes, set by the admin | No | claude.ai sharing (Editor / Viewer) |
| Activity log | Yes | No | No |
| PDF, CSV and backup downloads | Yes | Yes | Yes |
| Bank SMS sync | Yes, phone sends to the server | CSV import only | Yes, through a Google Sheet |

## Updating the claude.ai artifact

```
python scripts/build_artifact.py
```

Then publish `dist/tdd-payments.html` to the existing artifact URL with these capabilities: `db`, `downloads`, and `mcp` with Google Drive → `download_file_content`.

Artifact: https://claude.ai/artifact/668vaUY9XuomoRJ1DFoJTX

## Invoice links

**Send invoice** or **Copy link** on an invoice gives it a private link (`?invoice=…`). The client sees the invoice in the browser and can download the PDF; no sign-in needed. The invoice page and the invoice list show when the link was opened. Visits by signed-in team members, link previews in chat apps and refreshes within a minute are not counted. Drafts are never shown, and deleting an invoice ends its link. Open times are kept in `data/invoice-views.php`.

## Debt Tracker

A separate record of what the business owes. It never touches invoices, bills, transactions, payroll or reports. Debts, their payments and a change log are kept in `data/debts.php`, which the server creates with the first debt. The remaining balance is always worked out as original − opening payment − later payments, never stored. Admins and editors can make changes; viewers can look. It is not part of **Download backup**, so include `data/debts.php` when backing up the server.
