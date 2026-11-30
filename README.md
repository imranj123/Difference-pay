# TDD Payments

Invoices, estimates, bills, payroll, bank reconciliation and reports for The Difference Digital, in a single HTML file.

## Files

| File | What it is |
|------|------------|
| `index.html` | The whole app. This is the file to put on your server. |
| `dist/tdd-payments.html` | The claude.ai artifact copy, built from `index.html`. |
| `scripts/build_artifact.py` | Rebuilds the artifact copy after you change `index.html`. |

## Putting it on your server

1. Upload `index.html` to any web folder, for example `public_html/pay/index.html`.
2. Open it over **HTTPS**, for example `https://thedifferencedigital.com/pay/`.

It needs no build step, database or server code. It loads two things from the internet: Google Fonts and the jsPDF library from cdnjs, which makes the PDF invoices.

## How the two versions differ

| | Your server (`index.html`) | claude.ai artifact |
|---|---|---|
| Where the books are saved | This browser only (localStorage) | Shared cloud store; co-founders with Editor access see the same books |
| PDF, CSV and backup downloads | Yes | Yes |
| Bank SMS sync (Google Sheet) | No: needs the Google Drive connector | Yes |
| Login | None. Anyone with the link sees an empty app; data never leaves the browser | claude.ai account |

On the server version, clearing browser data erases the books. Use **Business setup → Download backup** regularly, and **Restore from backup** to move the books to another computer.

## Updating the claude.ai artifact

```
python scripts/build_artifact.py
```

Then publish `dist/tdd-payments.html` to the existing artifact URL with these capabilities: `db`, `downloads`, and `mcp` with Google Drive → `download_file_content`.

Artifact: https://claude.ai/artifact/668vaUY9XuomoRJ1DFoJTX
