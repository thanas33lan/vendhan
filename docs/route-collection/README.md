# Route Collection — docs

| File | What |
|---|---|
| `01-requirements.md` | Final requirements (everything agreed) |
| `02-ui-guide.md` | Minimal UI rules, the shared date-range control, screen sketches (app + website) |
| `phase-1-admin-setup.md` | Task for Claude Code: role, routes + map, weekly schedule, reasons, discounts, settings |
| `phase-2-field-app.md` | Task: Start/End Day, Today's Plan, check-in selfie, statement, quotation, collect, check-out |
| `phase-3-collections.md` | Task: verify / reject, receipts, cash handover, 3-level collections dashboard |
| `phase-4-tracking-rank.md` | Task: background GPS, live map, timeline, offline sync, optimized route, rank |

## How to use with Claude Code in VS Code
1. Work on branch `feature/route-collection` (or one branch per phase from it).
2. Open the phase file, copy everything below the line, paste into Claude Code.
3. Let it show its plan first; correct it before it codes.
4. When the phase's tests pass and you have tried it on the website / phone, merge, then start the next phase.
5. Run phases in order — each one uses the tables and helpers of the one before.
