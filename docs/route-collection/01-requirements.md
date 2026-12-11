# Route Collection — Requirements (final, v1.0 · 11-Dec-2026)

Field staff ("route users") visit the customers on their route, check in with a selfie, take orders as
quotations, collect payments with proof (or give a reason), and check out. Their movement is tracked all day.
Admin sets the routes, verifies every collection and sees everything. A route user sees only their own customers
and data — on the **app (Billora) and the website**.

---

## 1. Existing pieces to reuse (do not rebuild)

| Need | Existing |
|---|---|
| Roles and rights | `roles`, `role_permissions`, `permissions`; `can()` / `need()` in `includes/auth.php` |
| Own-customers-only login | `users.party_scope` + `user_parties` (`includes/party_scope.php`) |
| Customer location | `customers.latitude/longitude` (V044); the app already has "pick current location" |
| Ledger / statement (view, PDF, WhatsApp) | `includes/customer_ledger.php`, `admin/customers/statement_pdf.php`, app `statementSheet()` |
| Bills shared on WhatsApp | existing bill PDF + WhatsApp share in the app |
| Quotations | `quotations`, `quotation_items` (`admin/quotations/`) |
| Payments, cheques | `customer_payments`, `cheques` (pending / cleared / bounced) |
| Delete requests | `delete_requests` |
| Date range | website `date_range()` / `date_range_field()` (`includes/functions.php`); app chip group + `periodRange()` |
| Migrations | `config/migrations/V0xx__name.sql` — next free number is **V061** |

---

## 2. Role: "Route line collection"

New checkbox on the role form: **Route line collection role** (`roles.is_route_collection`).
When ticked, for every user with that role:

| Allowed | Not allowed |
|---|---|
| Quotations (order taking) | GST / cash billing, edit bill |
| View, download, WhatsApp-share statements and past bills | Delete anything |
| Edit own receipts **until admin verifies them** | Stock, purchases, suppliers, expenses, settings |
| Save a customer's location (current GPS) when it is missing | Shop-wide reports, other users' data |
| Own collections, own rank | Purchase price, margin, profit anywhere |

- `party_scope` is forced on; the user's customers = customers on their routes.
- Same limits on website and app; menus for blocked modules are hidden, not just disabled.
- No customer category tags. A customer with a due shows a **red "Due ₹x" badge**; darker red when overdue > 15 days.

---

## 3. Admin setup

### 3.1 Routes
- Route: name, area/beat, notes, active.
- Ordered customer list (drag to reorder); map view of all pins (Leaflet + OpenStreetMap).
- Customers without a location may be added; shown with a "No location" marker in the list.
  The route user saves the location at the first visit; after that only admin can change it.
- Per-customer **check-in radius override** (default from settings).

### 3.2 Weekly schedule
- Per user: a weekly schedule (Mon–Sun → route). **It repeats every week automatically.**
- Admin can edit it any time, or **override one date** (different route, or "absent / leave").
- Absent days do not count as missed visits in rank.
- The route user may reorder the day's stops (Optimized Route → Confirm) but cannot change the route.
- Unplanned visits: per-user switch "May visit customers not in today's plan".

### 3.3 Reason lists (admin edits)
- **No collection:** Shop closed · Owner not available · Promised to pay on date (asks date) · Payment dispute /
  bill mismatch · Cash not ready · Will pay online · Other.
- **Delay > 30 min:** Waiting for owner · Order discussion · Stock check / returns · Payment counting · Dispute · Other.
- **Reject collection:** Money not received in account · Screenshot fake / old / used twice · Amount mismatch ·
  Wrong customer · Cheque details wrong / unreadable · Cash handed over is short · Other.
- Every reason has an optional note.

### 3.4 Discount (set by admin only)
- Admin sets the **discount % from MRP** per customer, optionally per brand / item (most specific wins:
  item > brand > customer > **the product's own dealer price**). The product form already sets the dealer price as
  "MRP − %", so with no rule the % is (MRP − dealer price incl. GST) ÷ MRP. (Decided 11-Dec-2026; replaces "role default".)
- **Discounts are percentages only.** Typing `20` means **20 % off every product** — no `%` sign needed, never rupees.
  This is also how the shop discounts at billing time: when a route quotation is billed, each line carries its %.
  The product-row discount box on the website bill form and in the app (1.44.0) works the same way: `10` on a ₹1000 line = ₹100 off.
- The route user sees it read-only; they **cannot change** the %. Admin can change rates when billing.

### 3.5 Settings (Settings → Route collection)
| Setting | Default |
|---|---|
| Check-in radius | 100 m |
| Auto check-out: away distance / for how long | 250 m / 3 min |
| Delay limit | 30 min |
| GPS interval while on duty | 2 min |
| Auto End Day at | 21:00 |
| Idle stop shown on timeline after | 10 min |
| Overdue highlight after | 15 days (from bill date) |
| Voice order max length | 2 min |
| Rank weights | 40 / 25 / 20 / 15 (see §7) |

---

## 4. Route user — app (website has the same screens without GPS / camera actions)

### 4.1 Start Day / End Day
- Tracking only between Start Day and End Day; auto End Day at the set time.
- GPS point every 2 min (lat, lng, accuracy, battery). Stored on the phone when offline, uploaded later.

### 4.2 Today's Plan
Card per stop: code, name, type, place / beat, red due badge, status (Planned / Checked-in / Visited / Missed),
icons map · call · timer · notes, **Check In** button.

### 4.3 Optimized Route
- Orders stops from current position, nearest-next, **straight-line distance (free)**, shown as "≈ x km".
- Confirm saves the order to Today's Plan. Navigate opens Google Maps via a plain link (no paid API).

### 4.4 Check-in
- Allowed only inside the radius.
- **Live selfie with the customer** — front camera, no gallery. Stamped with time, GPS, user name.
- No saved location → ask to save the current location first, then check in.
- One open check-in at a time.

### 4.5 At the customer
- Statement: view, date range, PDF download, WhatsApp share. Past bills: view + WhatsApp share.
- Due shown as **"Due ₹10,000 · ₹4,000 awaiting verify"** (badge uses the ledger due).
- **Quotation (order taking)** — two ways, can be combined:
  - *Items:* product, **MRP → Discount % (admin's, read-only) → Rate**, qty, amount. Purchase price never shown.
  - *Capture:* **voice recording (max 2 min each)** and/or **photos of a handwritten list**; items optional.
  - Status: Taken → Seen by admin → Billed / Cancelled. Editable by the user until "Seen by admin".
- **Collect payment** (cash and online may both happen in one visit):
  - Cash: amount + **photo of cash** (required).
  - UPI / Bank: amount + reference no. + **screenshot** (required).
  - Cheque: amount + cheque no. / date / bank + **photo** (required).
  - Saved as **Awaiting verification** — not in the ledger yet.
  - On the spot the user shares on WhatsApp either the app's **acknowledgement**
    ("Received ₹x by Cash/UPI on date, subject to verification") or a **photo of a handwritten acknowledgement**
    (the photo is saved with the collection).

### 4.6 Check-out
- Manual, or automatic (geofence: away > 250 m for 3 min; next check-in; End Day).
- Due > 0 and nothing collected → **no-collection reason + note** required (promise date when chosen).
- Time spent > 30 min → **delay reason + note** required.
- After an automatic check-out, the questions are asked when the app opens next, before the next check-in.

### 4.7 Offline
Check-in, selfie, location save, collections, quotations (incl. voice/photos), reasons, GPS points all work
offline and sync later with the time they were actually done. Each record has a client UUID so a retry never
makes a duplicate.

---

## 5. Collections: verification, receipts, cash handover

### 5.1 Verification (admin, end of day)
- Queue per user and date with the proof photo; **Verify**, **Reject (reason + note)**, **Verify all for this user**.
- Verify → a `customer_payments` row is made (mode, date, created_by = route user), the ledger updates, and the
  **official receipt** goes on WhatsApp (automatic, or one tap by admin — setting).
- Reject → back to the user as **Needs correction**; they fix and resend, or admin cancels. Never in the ledger.
- The user can edit a collection while Awaiting or Needs correction; after verification only admin can.
- Cheques after verification follow the existing cheque flow (cleared / bounced).

### 5.2 Cash handover
- Cash in hand per user = cash collected − handed over.
- User records "Handover to office" (amount, note); admin **confirms received** (or marks short).
- Daily report: opening cash in hand, collected, handed over, closing.

---

## 6. Collections dashboard (Today / Yesterday / Date range)

1. **Users:** one card per user — grand total collected; sort by total (default, top first), name, cash,
   online, pending verification. A route user sees only their own card + "My rank: 3 of 12".
2. **One user:** Cash total, Online total (UPI / Cheque / Bank split), Grand total; each split into
   verified / awaiting.
3. **Cash list or Online list:** one row per customer — due before, collected, remaining, days overdue
   (red > 15). A customer who paid both ways appears in both lists with that part, plus a note
   "also paid ₹x by cash/online".

---

## 7. Rank (score out of 100; weights are settings)

| Part | Weight |
|---|---|
| Collection % = verified collected ÷ due on their customers at period start | 40 |
| Visit % = visited ÷ planned (absent days excluded) | 25 |
| Overdue > 15 days reduced (₹ at start vs end) | 20 |
| Proof quality = verified ÷ (verified + rejected) | 15 |

Tie → higher total collected. Default period: this month; any date range allowed.

---

## 8. Tracking & timeline (admin)

- **Live map:** each on-duty user's last point; colour: moving / idle > 15 min / no signal > 10 min.
- **Day timeline** per user: Start Day → path on map → each visit (in time, minutes spent, selfie, collected,
  reasons) → idle stops > 10 min → End Day. Totals: km travelled, time on duty, visits done / planned / missed.

---

## 9. New data (tables)

`route_settings` (or `settings` keys) · `routes` · `route_customers` (route, customer, seq, radius_m) ·
`route_schedule` (user, weekday, route) · `route_schedule_overrides` (user, date, route or absent) ·
`route_days` (user, date, started_at, ended_at, auto_ended) · `route_stops` (day, customer, seq, planned, status) ·
`visits` (user, customer, stop, client_uuid, in_at, in_lat/lng, in_distance_m, selfie, out_at, out_lat/lng,
out_mode, minutes, delay_reason_id, delay_note, nocollect_reason_id, nocollect_note, promise_date) ·
`route_reasons` (type, label, sort, active) · `route_collections` (client_uuid, visit, customer, user, mode,
amount, ref_no, cheque fields, proof, ack_photo, status, reject_reason_id, reject_note, verified_by/at,
payment_id) · `cash_handovers` · `gps_points` (user, at, lat, lng, accuracy, battery) ·
`route_discounts` (customer, brand or item, pct) · `quotation_files` (quotation, kind photo/voice, file, seconds).
Changes: `roles.is_route_collection`, `quotations.status` / `created_by` / `visit_id` if missing.

---

## 10. Phases

| Phase | Scope | Task file |
|---|---|---|
| 1 | Admin setup: role, routes + map, weekly schedule, reasons, discounts, settings, tables | `phase-1-admin-setup.md` |
| 2 | App field work: Start/End Day, Today's Plan, check-in selfie, statement, quotations, collections, check-out | `phase-2-field-app.md` |
| 3 | Verification, receipts, cash handover, collections dashboard | `phase-3-collections.md` |
| 4 | GPS tracking, live map, timeline, offline sync, optimized route, rank | `phase-4-tracking-rank.md` |
