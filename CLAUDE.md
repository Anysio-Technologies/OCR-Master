# OCR Master ("大师傅")

A general OCR that can read anything: receipts, invoices, forms, tables, screenshots, scans, multi-page PDFs, handwriting.

**Status: planned on 2026-12-14. Only the accuracy test (`benchmark/`) is written.** Full plan (Chinese): `docs/HANDOFF.md`. Where it differs from
this file, this file wins.

## Decided (2026-12-14)

- Languages: English, Malay, Chinese.
- Engine: the paid Claude API. The earlier plan was our own local models; the user gave that up for this project. `claude-haiku-5-5` reads first; `claude-sonnet-5-5` re-reads only
  hard or important files. If that is still unsure, a person checks.
- Re-read with Sonnet when Haiku says `confidence: low`, the user ticked handwriting or important, or a check fails
  (items don't add up to the total, impossible date).
- Returns JSON: full text, named fields, tables, confidence, unclear parts.
- Host: Exabytes shared hosting. No Python, GPU or permanent worker, so every read goes through a queue run by cron
  (`queue:work --stop-when-empty`).
- Stack: Laravel (PHP).
- All Anysio OCR uses this Claude API reader, water meters included (2026-12-15). The local water meter model in
  `..\Anysio-OCR` is dropped.
- PDFs are sent one page at a time.

## Where it is used (decided 2026-12-15)

- Part of Anysio products, not a standalone system.
- Anysio Hub (`..\Anysio-Hub`, branch `feature/receipt-ocr`): "Smart Receipt" reads the receipts customers upload when
  they pay their Anysio subscription. It is Anysio's own tool, always on when `ANTHROPIC_API_KEY` is set. Not sold.
- Anysio PMS (`..\Anysio-PMS`): OCR is a paid add-on ("Smart Scan"). Each customer has a switch saying they subscribe:
  - With it, they can use it.
  - Without it, they can't, but the feature is still shown to them, so they know it exists and can buy it.
  - Places, most used first:
    1. Tenant rent receipts.
    2. Tenant IC or SSM certificate.
    3. Owner SSM certificate.
    4. Lease stamping certificate.
    5. Deposit refund transfer.
    6. Contractor invoice on maintenance.
  - The user and a colleague agreed (2026-12-15) to try places 1 to 4 next:
    1. Rent receipts: fill in amount, payment date, method, reference and receipt number for the landlord's review,
       and check the amount, that the transfer succeeded, and that the receipt was not used before.
    2. Company tenant's SSM certificate: the company details. Tenant IC and passport are dropped (decided
       2026-12-15): too few samples to test on, and it is important personal data, so people type it.
    3. Owner SSM certificate: company name, new and old SSM numbers, address.
    4. LHDN stamp duty certificate: the Adjudication number.
  - Places 2 to 4 (SSM and LHDN) are on hold (decided 2026-12-16). No customer asked for them; they were listed only
    because PMS already has an upload with fields typed by hand. They are filled once per company or lease, so they
    save little, and there are no real samples to test on. Ship rent receipts and meters first.
- PMS water meter import keeps Excel and CSV and adds uploading meter photos, one photo per meter. It reads the black
  digits (m³), the red digits (litres) and the meter's serial number. Meter photos are part of the paid add-on. The second
  customer has not yet decided whether to use it; Anysio will offer them a lower price to win them over.
- Their real meter photos: `..\OCR-Samples\customer-meters` (62 photos, `answers.csv`). Tune only on `set=train`;
  `set=exam` is only for scoring. Many are taken upside down, some are dirty, dark or caught mid-turn.
- Meter test (`benchmark/meters.php`, 2026-12-15, 31 `set=train` photos, so tuning, not an exam):

  | Method | Reading right | Serial number right | Cost a photo |
  | --- | --- | --- | --- |
  | Haiku | 3/31 | 22/31 | RM0.002 |
  | Sonnet | 12/31 | 26/31 | RM0.02 |
  | Sonnet, told the wheel counts (`--digits`) | 19/31 | 26/31 | RM0.02 |
  | Plus two steps (`--crop`) | 21/31 | 23/31 | RM0.056 |

  - How `--crop` works: Sonnet finds the window, code cuts it out and enlarges it, and Sonnet reads it from two copies
    sent together, one turned 180°.
  - Asking the model to say which way is up failed: it found the window but often judged the turn wrong.
  - Most errors were wrong wheel counts and upside-down photos.
  - Of the 10 still wrong: 7 marked the digit `?`, so a person checks. One was 720 m³ off, which a last-month check
    catches. Two were wrong only in the red litres (0.14 m³) and would slip through.
  - Every photo said `confidence: low`, so confidence is useless here.
  - Serial numbers gain or lose a 0 in runs of zeros. Match them to the meter numbers PMS already has.
- The cheaper first step: Haiku finds the window (`--find-model=claude-haiku-5-5`) and gets 20/31 on train at RM0.042,
  about the same as Sonnet. Chosen for the exam.
- Exam on 2026-12-15, 30 `set=exam` photos, run once:
  - Reading right 20/30, serial number right 27/30, RM0.041 and 6.6 s a photo.
  - Of the 10 wrong:
    - 7 marked a digit `?`, so a person checks.
    - 1 was 100 m³ off, which a last-month check catches.
    - 2 would slip through: `10.jpg` is off by 0.1 m³ in the red litres, and `39.jpg`, a dark photo, reads 700.432
      instead of 711.432, 11 m³ too low.
  - So a person still has to confirm readings before bills go out. Show the photo beside each reading.
- Built in PMS on branch `feature/smart-scan-meters` (2026-12-15), not merged to main.
- After launch (decided 2026-12-15, not before): use customers' meter photos to measure and improve accuracy. Each
  scan is linked to the reading a person saved, so every photo comes with a checked answer. First build a super admin
  report per month: share of photo readings equal to the saved reading, unclear and wrong-meter counts, photos and
  cost. Before using photos as an exam: customers' terms must allow it, photos stay on the server, a person spot-checks
  the saved answers, and tuning and exam photos are kept apart (by month or meter). This improves the method (prompt,
  cut-out, hints), not the model: the API does not learn from them.

## Still open (ask the user, then record the answers here)

- No customer has asked for receipt or document OCR yet (2026-12-15): it is built ahead. Keep it general and small until
  one does.
- Price of the PMS add-on and its monthly limit. The user is unsure. Decide once the meter accuracy and cost are measured
  and the PMS subscription price is known.
- Files per month.
- Export to Excel or CSV.
- Exabytes limits: shortest cron interval, PHP execution time, PHP version.

## Reading rules (for the prompt)

Copy exactly: no corrections, no filling in, no translating. Mark what can't be read as `[?]`, never guess. Keep table
rows and columns.

## Claude API notes (checked 2026-12-14)

- Get the JSON with structured outputs (`output_config.format`), not only by asking for it in the prompt.
- Haiku 5.5 and Sonnet 5.5 reject `temperature: 0` and prefilled answers with a 400.
- Thinking is on by default: a response can start with a `thinking` block, so pick blocks by `type`. Thinking counts
  toward `max_tokens`. Set `effort` explicitly and test which level reads best.
- Check `stop_reason` before parsing: `max_tokens` means text is missing, `refusal` means no answer.
- One image is up to 4,784 tokens at full resolution. Don't shrink images before measuring what it does to small print.

## Accuracy test

```
composer install -d benchmark
php benchmark/receipts.php ..\OCR-Samples\public-sroie-tuning --limit=3   # try it
php benchmark/receipts.php ..\OCR-Samples\public-sroie                    # the exam, 40 receipts
php -d memory_limit=1G benchmark/read.php ..\OCR-Samples\general-tuning     # any photo or PDF, checked by eye
```

- Needs `ANTHROPIC_API_KEY` in `.env` (see `.env.example`) and costs money per photo. Results go to `<folder>-results\claude`.
- Change the prompt or effort only by what `public-sroie-tuning` shows, then run the exam.
- Exam on 2026-12-14, 40 printed receipts: Haiku 5.5 (effort medium) got shop 39, date 39, total 40, at RM0.004 a page
  and 6.5 s. The local GPU model in `..\Anysio-OCR` got 37, 37, 40. Receipts only.
- Both exam mistakes said `confidence: high`, so confidence alone doesn't catch errors. Check values in code too.
- Haiku copies a date like `24-01-16` correctly into full_text but can turn it into the wrong ISO date. `read.php` already does
  this (`checks.php`); `receipts.php` still asks for an ISO date, so changing it means running the exam again.

`read.php` has no answers to score against: it makes `check.html`, each original beside what was read, for a person to mark.

- `general-tuning` on 2026-12-15, 48 files (53 pages: bills, handwriting, Chinese, Malay forms, menus, PDFs), Haiku with the
  first prompt: the user marked 43 right, 7 small mistakes, 3 big. Marks: `marks-2026-12-15.csv` in that run's folder.
  Claude's own check found two more the user had passed (`own-bill-coffee`, `own-bill-packing-list`), and read
  `en-handwritten-form-3` as 34 like Haiku, where the user says 84.
- 9 of the 10 marked pages said `confidence: low`, as did 13 others. So `low` is worth a second look here.
- The prompt was then changed for tilted labels, table columns and totals, RM0.0055 a page. It fixed the police report and the
  missing Large prices on the menu. This run is not marked by a person, and these files shaped the prompt, so it is no
  exam: that needs new photos.
- Still wrong: `own-bill-coffee` puts values one row off (Total 0.00, Discount 17.80), also with the new prompt. Catch it in
  code: the items add up to 17.80. Sonnet got its labels right at about 15 to 20 times the price, but misread the 19-digit
  order number that Haiku had right. Where the two differ, a person checks.
- `checks.php` (2026-12-15) checks every answer in code: totals must add up from some total, discounts and charges to
  the amount due, and dates must be real. It converts dates to YYYY-MM-DD, day first. On the 53 pages it flagged only
  `own-bill-coffee`, the one known wrong total, with no false alarms. Pages to read again or check: low confidence or a
  failed check, 23 of 53 here.
- Made-up payment screenshots and maintenance slips (`benchmark/synthetic.php`, 2026-12-15, invented banks and people,
  handwriting fonts, some made to look like phone photos). If a folder has `answers.json`, `read.php` scores it.
  `synthetic-tuning` 8/8 and `synthetic-exam` 22/22: every amount, date, status, reference, payee, slip number, unit,
  total and technician was read, RM0.003 a page. These are far neater than real ones (clean renders, tidy fonts), so they
  show the fields can be read, not how often real photos are. The exam had no pending payments, and the ticked status
  on slips was not scored. Status usually sat only in full_text, not in fields: a product needs fixed fields per type.
- 11 real Touch 'n Go eWallet screenshots (`tng-exam`, the user's own, 2026-12-15), answers typed by Claude: amount,
  date, status, payee and transaction number 11/11, at RM0.004 a page. The 37 to 45 character wallet reference
  (钱包参考号) was wrong on 5 of 11: it drops or adds a 0 in long runs of zeros, and 2 of those said `high`. Claude's typed
  answers had the same mistake until the zeros were counted by pixels. Match payments on amount, date, payee and the
  shorter transaction number, not on the wallet reference.
- 9 of the user's own Public Bank transfer screenshots (`own-bank-transfers`, 2026-12-15, one pair is the same file), read
  with PMS's receipt reader (copied from Hub): amount, date, reference and payee 9/9, but "successful" 1/9. Public Bank
  DuitNow receipts print no status word, only a green tick and "DuitNow Status Code U000". The prompt now copies a status
  code when there is no status word, and code counts U000 as successful: then 9/9 on everything, RM0.004 a page. Tuned on
  these files, so no exam; all are one bank and all successful. Hub's reader still has the old prompt.
- First exam file, an RHB PDF (`own-bank-transfers-exam`, 2026-12-15): Haiku read amount, date, status, reference and payee
  right, but code could not turn "8:20PM Friday, 27 Nov 2026" into a date (the time came first). Fixed in code; the file
  has now been seen, so the next exam needs new files.
- Second exam file, a Public Bank receipt in another layout (`pbb-10`, "Money Sent"): Haiku again read all five right; code
  did not know "Money Sent" meant successful. Fixed (sent, paid, transferred, dihantar; "Received" stays unsure).
- Two Hong Leong Connect receipts (`hlb-exam`, 2026-12-15): an own-account transfer of RM0.01 and a McDonald's card
  payment, so no rent transfer, no payee and no DuitNow reference. Haiku copied amount, date and status right; code
  did not know the status 已扣款 (debited) meant successful. Fixed (已扣款, debited, didebit). A real Hong Leong exam
  still needs a transfer to someone else.
- So far Haiku has misread nothing on 13 bank receipts; all four problems were in our code. Each bank words things its
  own way, so check new banks' wording before trusting the success check.
- Rent receipts in PMS are built on branch `feature/smart-scan-receipts` (2026-12-15): Record Payment shows the tenant's
  proof, fills date, method and reference, and checks amount against the balance, success, date, and a receipt sent
  before (same file or reference).
- Rent receipt exam (`rent-receipts-exam`, 2026-12-16, 9 real receipts the user uploaded, run once with PMS's reader):
  Maybank, Public Bank x2, RHB company banking x2, Ryt Bank, Touch 'n Go transfer, Touch 'n Go DuitNow QR to a
  merchant, and a failed page; three are phone photos of a screen.
  - Haiku: amount, date, reference and payee 9/9, "successful" 4/9, RM0.0025 and 2.7 s a file. Photos of a screen made
    no difference.
  - Sonnet re-read the 5 wrong and the 1 `low`: the same answers at RM0.044 a file, so it did not help here.
  - All 5 misses were left unsure, none was called paid: code did not know 已付 or "Activity Denied", and the Ryt and
    RHB "Transaction Log Inquiry" receipts print no status word. Again nothing was misread; the problems were in our code.
  - Fixed in PMS (2026-12-16): 已付 counts as paid and "denied" as failed (then 6/9), and a receipt with only a wallet
    reference is checked for reuse by it and filled as e-Wallet. Receipts with no status word stay unsure for a person.
  - Waiting for new receipts (the user has none now, and these 9 have been seen): a field that marks a merchant payment
    (DuitNow QR), and telling the prompt that `bank` is the bank that made the receipt (Haiku wrote the beneficiary
    bank, MAYBANK, on both RHB logs). Both change the prompt, so they need a fresh exam.
- Long numbers can change between runs (`zh-receipt-11`, `zh-receipt-12`), and messy Chinese handwriting stays weak.

## Rules

- Never commit photos, customer data or API keys. The API key lives in `.env`.
- Measure accuracy on real files before claiming any.
- Test samples are in `..\OCR-Samples`, outside every repo. `..\Anysio-OCR\CLAUDE.md` says which are exam photos: never train or tune on those.
