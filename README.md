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

It needs no build step, database or server code.

### Automatic deploys from GitHub

`.github/workflows/deploy-ftp.yml` uploads `index.html` to the server over FTP every time it changes on GitHub. Add four repository secrets first (**Settings → Secrets and variables → Actions → New repository secret**):

| Secret | Example |
|--------|---------|
| `FTP_SERVER` | `ftp.thedifferencedigital.com` |
| `FTP_USERNAME` | your FTP user |
| `FTP_PASSWORD` | your FTP password |
| `FTP_DIR` | `/public_html/pay/` (end with `/`) |

To deploy without changing anything, open **Actions → Deploy to server → Run workflow**. Other files on the server are never deleted. It loads two things from the internet: Google Fonts and the jsPDF library from cdnjs, which makes the PDF invoices.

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
