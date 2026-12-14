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
- Separate from `..\Anysio-OCR`, which keeps water meters on its own local models. Don't read meters here.
- PDFs are sent one page at a time.

## Still open (ask the user, then record the answers here)

- Which document types come first, and which fields each needs.
- Files per month.
- Export to Excel or CSV.
- A standalone system, or part of an Anysio product.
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
- Haiku copies a date like `24-01-16` correctly into full_text but can turn it into the wrong ISO date. Next: have it
  return the date as printed and convert it in code (`iso_date`).

`read.php` has no answers to score against: it makes `check.html`, each original beside what was read, for a person to mark.

- `general-tuning` on 2026-12-15, 48 files (53 pages: bills, handwriting, Chinese, Malay forms, menus, PDFs): Haiku read all
  of them, RM0.005 a page. Not marked yet, so no accuracy known.
- Worst error seen: on tilted photos Haiku can put values beside the wrong label, one row off (`ms-police-report-1`,
  `own-bill-coffee`: Total 0.00, Discount 17.80). It can also scramble table columns while saying `high`
  (`own-bill-packing-list`).
- Sonnet got those labels right on both, at RM0.08 to 0.12 a page (about 20 times Haiku), but misread the 19-digit order
  number that Haiku had right. Where the two differ, a person checks.

## Rules

- Never commit photos, customer data or API keys. The API key lives in `.env`.
- Measure accuracy on real files before claiming any.
- Test samples are in `..\OCR-Samples`, outside every repo. `..\Anysio-OCR\CLAUDE.md` says which are exam photos: never train or tune on those.
