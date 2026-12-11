# Phase 1 — Admin setup (role, routes, schedule, reasons, discounts, settings)

> Paste everything below the line into Claude Code (VS Code) on branch `feature/route-collection`.

---

Read first: `docs/route-collection/01-requirements.md` (§1–§3, §9) and `docs/route-collection/02-ui-guide.md`
(§1, §2.3, §4.1, §4.2). Then read `includes/auth.php`, `includes/party_scope.php`, `admin/settings/roles.php`,
`config/schema.sql` (roles, permissions, customers, quotations), the last two files in `config/migrations/`
and `tests/party_scope.php` to follow the project's patterns. Plan before coding and show me the plan.

## Build

1. **Migration `V061__route_collection.sql`** (and the same tables appended to `config/schema.sql`):
   `roles.is_route_collection`, `routes`, `route_customers`, `route_schedule`, `route_schedule_overrides`,
   `route_reasons` (seeded with the three default lists in §3.3), `route_discounts`, route settings keys
   (defaults in §3.5), and `permissions` rows for the new admin pages (module "Route Collection").
   Phase 2–4 tables are **not** part of this phase.
2. **Role form** (`admin/settings/roles.php`): checkbox "Route line collection role". When ticked, saving the
   role switches off billing, bill edit, all delete rights, stock, purchases, suppliers, expenses, settings,
   shop-wide reports and purchase-price viewing, and users of that role get `party_scope = 1`.
   Add a helper `is_route_user(?array $u = null): bool` in a new `includes/route_collection.php`.
3. **Route users see only their routes' customers:** keep `user_parties` in sync from routes + schedule
   (a user's customers = all customers on any route in their weekly schedule or a future override).
   One function `route_sync_parties(int $userId)` called whenever a route, its customers or a schedule changes.
4. **Routes page** `admin/route/routes.php`: list + create / edit route; ordered customer list (drag to
   reorder, add by customer search, remove), per-customer radius override, "No location" marker;
   **Leaflet + OpenStreetMap** map beside the list (CDN with a pinned version, as other libs are loaded).
5. **Schedule page** `admin/route/schedule.php`: grid users × Mon–Sun (route dropdown per cell),
   week picker, date overrides (route or Absent) shown as amber chips; per-user switch "May visit customers
   not in today's plan".
6. **Reasons page** `admin/route/reasons.php`: three tabs (No collection / Delay / Reject); add, rename,
   reorder, switch off (no hard delete — reasons are referenced later).
7. **Discounts page** `admin/route/discounts.php`: discount % from MRP per customer, optional per brand / item;
   function `route_discount_pct(int $customerId, int $itemId): float` (item > brand > customer > the product's dealer price as % below MRP).
   The % is typed as a plain number: `20` = 20 % off each product.
8. **Settings → Route collection** section with the §3.5 settings.
9. **Date range:** add presets `yesterday`, `week`, `last_month` to `date_preset()` and quick buttons + `‹ ›`
   step buttons to the `.js-daterange` picker (`assets/js/app.js`) without breaking existing pages.
10. Sidebar group "Route Collection" (only for admin / roles allowed), using bootstrap-icons.

## Rules
- Follow the existing code style: plain PHP 8, PDO helpers (`all`, `scalar`, …), `need()` on every page,
  `check_csrf()` on every POST, `e()` for output, `__()` for every visible word.
- No new frameworks. Admin keeps full rights; a route user must get "Not allowed" on every admin page here.

## Tests
`tests/route_setup.php` (throwaway DB like `tests/party_scope.php`): role flag removes the rights; route user
sees only their routes' customers after `route_sync_parties()`; schedule + override resolve the right route
for a date; discount precedence; date presets `yesterday` / `week` / `last_month`. Run it and
`php tests/party_scope.php`; both must pass.

## Done when
Admin can make a route-collection role, create routes on the map, set a weekly schedule with overrides,
edit reasons, discounts and settings; a route user logging in to the website sees only their customers and
none of the blocked menus. Commit with a message in the project's style.
