# Route Collection — UI Guide

There is a lot of information in this feature. The rule is: **show one number first, the detail one tap away.**
Every screen must still work at 360 px wide (cheap Android phones) and on the website.

---

## 1. Principles

1. **One headline per screen.** A big amount or count at the top; lists below. No dashboards of 12 tiles.
2. **Drill down, don't widen.** Users → one user → Cash / Online → customers. Each level is a new screen
   (app) or a new panel (website), with a back arrow and a breadcrumb on the website.
3. **Only three colours carry meaning:**
   `--due` red = money owed / overdue · `--good` green = collected / verified · `--warn` amber = awaiting /
   needs action. Everything else is neutral (`--text`, `--muted`, `--line`). Brand blue only for buttons.
4. **Badges, not columns.** Status, due, overdue, "awaiting verify" are small pill badges on a card.
5. **Required inputs are obvious.** A reason dropdown that blocks check-out opens as a bottom sheet with the
   dropdown first, note second, one Save button; nothing else on the sheet.
6. **Big tap targets** (min 44 px). One primary button per screen, full width at the bottom on the app.
7. **Empty states say what to do:** "No route today. Ask admin to set your weekly schedule."
8. Reuse existing tokens and components: app `mobile/www/app.css` (`--brand`, `--due`, `--good`, `--warn`,
   `--card`, `--radius`, chips, `sheet()`), website Bootstrap 5 + bootstrap-icons. **No new UI libraries**
   except Leaflet for maps.
9. Amounts: `₹1,23,456` (Indian grouping), no paise on cards, paise in detail rows.
   Dates `09-Dec-2026`, times `12:15 pm`. Durations `42 min` / `1 h 05 min`.
10. Dark mode must work (the app already has dark tokens — use them, never hard-code colours).

---

## 2. Date range — one control everywhere

The same control on every report, list and dashboard in this feature (app and website).

### 2.1 Presets
`Today` · `Yesterday` · `This week` · `This month` · `Last month` · `Custom…`
Default: **Today** (dashboards and collections), **This month** (rank, reports).

### 2.2 App — period bar

```
┌──────────────────────────────────────────┐
│  ‹   Today · 11-Dec-2026          ▾   ›  │   ← sticky under the header
└──────────────────────────────────────────┘
```
- Tap the middle → bottom sheet with the preset chips; `Custom…` shows From / To (native date inputs,
  `max` = today) and an **Apply** button.
- `‹` / `›` step back / forward by the same length (Today → Yesterday; This month → last month;
  a 7-day custom range → the previous 7 days). `›` is disabled when it would go past today.
- The chosen period is remembered per screen for the session (sessionStorage), not forever.
- Build it once as `periodBar(key, default, onChange)` in `mobile/www/app.js`, reusing `periodRange()` and
  `ymd()`; add `yesterday` and `week` to `periodRange()`.

### 2.3 Website
- Extend the existing `date_range_field()` / `.js-daterange` picker: add presets `yesterday`, `week`,
  `last_month` to `date_preset()` and show them as quick buttons in the picker, plus `‹ ›` step buttons
  beside the box. Keep the `from` / `to` GET params so links and exports keep working.

---

## 3. App screens (route user)

The route user's home replaces the shop home. Bottom bar (4 tabs): **Today · Customers · Collections · Me**.

### 3.1 Today
```
┌ Today's Plan (11-12-2026) ───────────── [Start Day] ┐
│ Surandai route · 19 stops · 6 visited · ₹18,450     │  ← one summary line
│ [ Optimized route ]                                  │
├──────────────────────────────────────────────────────┤
│ 1  Ramesh Auto Works            ● Planned            │
│    CHNL2852213 · Sub dealer · Surandai               │
│    [Due ₹12,400 · 23 d]                              │  ← red badge; darker when >15 d
│    📍  📞  ⏱  📋                       [Check In →]  │
├──────────────────────────────────────────────────────┤
│ 2  Arun Auto Spares             ✓ Visited  12:40 pm  │  ← visited cards tinted green, collapsed
└──────────────────────────────────────────────────────┘
```
- Before Start Day the list is visible but Check In is disabled with a hint.
- A checked-in customer is pinned to the top with a live timer (amber after 30 min).

### 3.2 Visit screen (after check-in)
```
Ramesh Auto Works                      ⏱ 12 min
Due ₹12,400 · ₹4,000 awaiting verify
┌─────────────┬─────────────┬─────────────┐
│  Collect ₹  │  Quotation  │  Statement  │   ← three big tiles
└─────────────┴─────────────┴─────────────┘
Today at this shop: ₹2,000 cash (awaiting) · 1 quotation
                                 [ Check out ]
```

### 3.3 Collect
- Step 1: mode chips `Cash` `UPI` `Bank` `Cheque`.
- Step 2: amount (numeric keypad), mode fields, **proof photo tile** (camera; gallery allowed only for
  UPI / bank screenshots).
- Step 3: Save → success sheet with **Share acknowledgement** (WhatsApp) and **Photo of written ack**.
- Saving cash and then UPI for the same visit is normal: after save, offer "Add another payment".

### 3.4 Quotation
- Top: two tabs `Items` | `Voice / Photo`.
- Item row: name, `MRP ₹450 · −12% → ₹396` (discount greyed, read-only), qty stepper, amount.
  **Never show purchase price.**
- Voice: big hold-to-record button, countdown from 2:00, list of recordings with play / remove.
- Photo: camera tiles, up to 5.

### 3.5 Check-out reason sheet
Only when needed; one sheet per question, shown in order: no-collection reason → delay reason.

### 3.6 Collections (own)
Period bar on top, then:
```
Collected            ₹18,450
  Cash   ₹11,200  ›          (verified ₹6,000 · awaiting ₹5,200)
  Online ₹7,250   ›          UPI ₹5,250 · Cheque ₹2,000 · Bank ₹0
Cash in hand         ₹5,200   [Hand over]
Needs correction     1        ›   (amber, only when > 0)
```
Tap Cash / Online → the customer list (§4.3 row layout).

### 3.7 Me
My rank card (`3 of 12 · 78 / 100`, with the four parts as thin bars), today's km and time on duty,
Start / End Day, settings.

---

## 4. Website screens (admin)

Sidebar group **Route Collection**: Live map · Schedule · Routes · Verify · Collections · Cash handover ·
Reports · Settings.

### 4.1 Routes
Split view: left = ordered customer list (drag handle, no-location marker, radius), right = Leaflet map.
Clicking a list row highlights the pin and the reverse.

### 4.2 Schedule
Grid: rows = route users, columns = Mon … Sun, each cell a route dropdown. Above it: a week picker with
the date overrides of that week shown as amber chips in the cell ("Thu: Alangulam", "Sat: Leave").

### 4.3 Collections dashboard (3 levels)
- **Level 1:** user cards in a grid (3–4 per row desktop, 1 per row phone). Card: photo, name,
  **₹ total** (big), `Cash ₹x · Online ₹y`, amber "₹z awaiting" if any. Sort dropdown top right.
- **Level 2:** the user's Cash / Online totals as two large cards + the UPI / Cheque / Bank split.
- **Level 3:** table — Customer · Due before · Collected · Remaining · Days overdue · Status · Proof (thumb).
  Paid-both-ways rows carry a small "also ₹x online" note. Overdue > 15 shown as a red badge.

### 4.4 Verify
Queue grouped by user → date. Each row: customer, mode, amount, proof thumbnail (click = large view),
`Verify` (green) and `Reject` (opens reason + note). Header button: **Verify all for {user}** with a
confirm showing count and total.

### 4.5 Live map & timeline
- Live map: one pin per on-duty user (photo avatar), colour by state; list on the left with last-seen time.
- Timeline: map path on the right, vertical timeline on the left (Start → visits → idle stops → End);
  totals strip on top (km · time on duty · done / planned / missed).

---

## 5. Checklist for every new screen
- [ ] Works at 360 px and in dark mode
- [ ] Uses the period bar / `date_range_field()` where there is a date
- [ ] Route user sees only own data (check with a second route user)
- [ ] No purchase price, margin or delete button for a route user
- [ ] Empty, loading and offline states written
- [ ] All words go through the existing translation (the app's screen-language helper, `__()` on the website)
