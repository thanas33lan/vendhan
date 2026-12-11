# Phase 2 — Field work in the app (and the same screens on the website)

> Paste everything below the line into Claude Code (VS Code). Phase 1 must be merged first.

---

Read first: `docs/route-collection/01-requirements.md` (§2, §4, §5.1 "edit until verified"),
`docs/route-collection/02-ui-guide.md` (§1, §2.2, §3), and `includes/route_collection.php` from Phase 1.
Then read `admin/api/mobile.php` (how actions are added: `case '…':`), `mobile/www/app.js` (router object
`routes`, `frame()`, `sheet()`, `chipGroup()`, `periodRange()`, the existing camera / location / WhatsApp
share code) and `mobile/www/app.css`. Plan first and show me the plan.

**Naming:** the app's router object is already called `routes` (`routes.customer = …`). Name the new screens
`routes.rcToday`, `routes.rcVisit`, … and keep feature code prefixed `rc` so it never clashes.

## Build

1. **Migration `V062__route_visits.sql`**: `route_days`, `route_stops`, `visits`, `route_collections`
   (status: awaiting / needs_correction / verified / rejected / cancelled), `quotation_files`;
   `quotations.status` / `created_by` / `visit_id` if missing. Every app-created row has `client_uuid` UNIQUE.
2. **API actions** in `admin/api/mobile.php` (route users only, own data only):
   `rc_today`, `rc_day_start`, `rc_day_end`, `rc_reorder`, `rc_checkin` (radius check server-side,
   selfie upload), `rc_save_location` (only when the customer has none), `rc_checkout` (enforces the two
   reason rules), `rc_collect` / `rc_collect_edit` (blocked once verified), `rc_ack` (acknowledgement text +
   PDF/picture), `rc_quote_save` (items with admin discount, voice ≤ 2 min, photos), `rc_reasons`.
   Re-sending the same `client_uuid` returns the saved row (no duplicates).
3. **Route-user app home**: when `me` says the role is route collection, show only the bottom bar
   **Today · Customers · Collections · Me**; hide billing, stock, purchases, settings and every delete.
4. **Today** (UI guide §3.1): period-independent; Start Day / End Day; stop cards with the red due badge.
5. **Check-in**: GPS → distance check → front-camera live selfie (no gallery), stamped with time, GPS, name.
   No saved location → save current location first.
6. **Visit screen** (§3.2) with Collect / Quotation / Statement tiles and live timer (amber after 30 min).
7. **Collect** (§3.3): cash photo / UPI-bank screenshot / cheque photo required; "Add another payment";
   success sheet with **Share acknowledgement** and **Photo of written ack**.
8. **Quotation** (§3.4): Items tab with MRP → admin discount (read-only) → rate; **no purchase price in the
   API response at all**; Voice / Photo tab (hold to record, 2:00 countdown, up to 5 photos).
9. **Statement**: reuse the existing statement sheet (view, PDF, WhatsApp) and bill share; due shown as
   "Due ₹x · ₹y awaiting verify".
10. **Check-out**: reason sheets (§3.5). Auto check-out in this phase = at the next check-in and at End Day;
    questions are asked on next open. (Geofence auto check-out is Phase 4.)
11. **Period bar** component `periodBar()` (UI guide §2.2) — add `yesterday` / `week` to `periodRange()`.
12. **Website**: the same visit / collect / quotation / statement screens for route users (no GPS / camera:
    collection proof by file upload, no check-in).
13. Admin side, read-only for now: quotations list shows voice / photos and status Taken → Seen by admin.
14. Bump the app version (`mobile/package.json`, `mobile/android/app/build.gradle`) as the project does.

## Tests
`tests/route_visits.php`: radius check; check-out blocked without reasons when due > 0 / > 30 min;
collection edit allowed until verified; duplicate `client_uuid` returns the same row; quotation API never
returns purchase price; route user A cannot read route user B's customer, visit or collection.

## Done when
On a phone, a route user can Start Day, check in with a selfie at a customer, see the statement, take a
quotation (items, voice, photo), collect cash + UPI with proof, share the acknowledgement, check out with the
required reasons, and End Day. Nothing reaches the ledger yet. Commit in the project's style.
