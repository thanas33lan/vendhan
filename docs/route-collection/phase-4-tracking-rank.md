# Phase 4 — GPS tracking, live map, timeline, offline sync, optimized route, rank

> Paste everything below the line into Claude Code (VS Code). Phases 1–3 must be merged first.

---

Read first: `docs/route-collection/01-requirements.md` (§3.5, §4.1, §4.3, §4.6, §4.7, §7, §8) and
`docs/route-collection/02-ui-guide.md` (§3.1, §3.7, §4.5). Then read `mobile/capacitor.config.json`,
`mobile/package.json`, the Android manifest, and the Phase 2 `rc_*` code in `mobile/www/app.js`.
Plan first and show me the plan — especially the background-location approach, because it needs a Capacitor
plugin and Android permissions (foreground service with a visible notification while on duty).

## Build

1. **Migration `V064__route_tracking.sql`**: `gps_points` (user, at, lat, lng, accuracy, battery,
   client_uuid UNIQUE, index user + at).
2. **Background location** between Start Day and End Day: point every 2 min (setting), foreground-service
   notification "On duty — location shared with the office", stops at End Day / auto End Day (21:00).
   Ask permission with a clear explanation screen first; if denied, the user cannot Start Day.
3. **Geofence auto check-out**: away from the checked-in customer > 250 m for 3 min → automatic check-out
   (`out_mode = auto_geofence`); reason questions on next open as in Phase 2.
4. **Offline queue**: one local queue (IndexedDB or Capacitor Preferences) for check-ins, selfies, locations,
   collections, quotations (voice / photos), reasons, GPS points; sync in order when online with
   `client_uuid`; times are the real device times; a small "3 waiting to upload" badge in the header.
   Today's plan, reasons, discounts and the route's customers (with dues) are cached for offline use.
5. **Optimized Route** (app): nearest-next from current position, straight-line (haversine) distance shown as
   "≈ x km" between stops; Confirm saves via `rc_reorder`; navigate opens a Google Maps link (no API key).
6. **Live map** `admin/route/live.php` (Leaflet + OSM): last point per on-duty user, colours moving /
   idle > 15 min / no signal > 10 min, list with last-seen; auto refresh every 60 s.
7. **Timeline** `admin/route/timeline.php?user=&date=`: path on the map, vertical timeline (Start Day →
   visits with time, minutes, selfie, collected, reasons → idle stops > 10 min → End Day), totals
   (km from GPS points ignoring jumps with accuracy > 100 m, time on duty, done / planned / missed).
8. **Rank** (§7): `route_rank(from, to)` in `includes/route_collection.php`; weights from settings; absent
   days excluded; tie → higher total. Admin reports page with the full table; app **Me** tab shows own rank
   card only ("3 of 12 · 78 / 100" + four bars), period bar default This month.
9. **Missed visits**: at End Day (or the next day) planned stops not visited become Missed.
10. Bump the app version.

## Tests
`tests/route_tracking.php`: km calculation ignores bad-accuracy jumps; idle stop detection; geofence
check-out decision; duplicate GPS / queue uploads ignored by `client_uuid`; rank maths on a fixed data set
(including tie and absent days); route user cannot read another user's points or rank details.
Manual check on a real phone: screen off for 20 min while on duty still records points.

## Done when
Admin sees every on-duty user live and can replay any day's timeline with km and visits; the app works with
no signal and syncs later without duplicates; auto check-out works by distance; route users see their rank.
Commit in the project's style.
