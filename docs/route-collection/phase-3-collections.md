# Phase 3 — Verification, receipts, cash handover, collections dashboard

> Paste everything below the line into Claude Code (VS Code). Phases 1–2 must be merged first.

---

Read first: `docs/route-collection/01-requirements.md` (§5, §6) and `docs/route-collection/02-ui-guide.md`
(§2, §3.6, §4.3, §4.4). Then read `includes/route_collection.php`, the Phase 2 API actions, how
`customer_payments` and `cheques` rows are made today (customer "Receive payment" on the website and in the
app), `includes/receipt_pdf.php`, and the WhatsApp receipt send. Plan first and show me the plan.

## Build

1. **Migration `V063__route_cash.sql`**: `cash_handovers` (user, amount, note, at, status
   pending / received / short, confirmed_by, confirmed_at, short_amount).
2. **Verify page** `admin/route/verify.php` (UI guide §4.4): queue by user → date, proof viewer,
   **Verify**, **Reject** (reason from the Reject list + note), **Verify all for {user}** with a confirm
   showing count and total.
   - Verify → create the `customer_payments` row (and `cheques` row for cheques) through the **same code path
     as a normal receipt** (no copy-paste), `created_by` = route user, link `payment_id`, then send / offer the
     official WhatsApp receipt (setting: automatic or one tap).
   - Reject → status `needs_correction`; the app shows it under Collections → Needs correction; the user edits
     and resends (back to awaiting); admin may Cancel instead.
   - After verify only admin can edit, through the existing payment edit.
3. **Cash handover**: app button "Hand over" on Collections (amount defaults to cash in hand);
   admin page `admin/route/cash.php` to confirm received / mark short; daily cash report per user
   (opening, collected, handed over, closing).
4. **Collections dashboard** `admin/route/collections.php` — three levels exactly as §6 / UI §4.3:
   user cards sorted by total (sort dropdown: total, name, cash, online, awaiting) → user Cash / Online with
   UPI / Cheque / Bank split and verified / awaiting → customer table (due before, collected, remaining,
   days overdue from bill date, red > 15, "also paid ₹x by cash/online" note, proof thumbnail).
   Date range = `date_range_field()` with the new presets; default Today.
5. **App Collections tab** for the route user (UI §3.6) with the period bar: own totals, cash in hand,
   needs correction, drill-down to the cash / online customer lists. Own card only — never other users.
6. Put the shared money queries in `includes/route_collection.php` (one function per level) so the website
   and the app API use the same numbers.

## Tests
`tests/route_collections.php`: verify creates exactly one payment and the ledger due drops; reject never
touches the ledger; needs_correction → edit → awaiting; cheque verify creates a pending cheque; a customer who
paid cash + UPI appears in both lists with the right parts; level 1 total = level 2 total = sum of level 3;
cash in hand = collected − received handovers; overdue days from bill date; route user sees only own totals.

## Done when
Admin verifies or rejects a day's collections in a few clicks, receipts go on WhatsApp after verification,
cash handovers balance, and the 3-level dashboard numbers agree on website and app for Today / Yesterday /
any range. Commit in the project's style.
