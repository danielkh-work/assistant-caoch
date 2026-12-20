# RPP & Group Management — QA Report

Run date: **2026-12-21**
Scripts and screenshots: `qa/rpp/` in the frontend repository (`coach-vue`).

All testing below was done against a **local** environment with a purpose-built
fixture. No production data was read, written, or used.

---

## 1. Summary

| Suite | Result |
|---|---|
| Backend — `php artisan test` | **544 passed**, 68 failed, 4 skipped |
| Frontend — `npx vitest run` | **65 passed**, 1 pre-existing suite collection failure |
| Browser — Playwright, 5 scripts | **36 of 36 assertions passed** |

**The 68 backend failures are the pre-existing baseline.** They were counted before
any of this work began and the number has not moved. 544 passed = the 531 that
passed at the end of the previous phase plus the 13 tests added in the final review.
No test that passed before this work fails now.

---

## 2. Browser QA — what was actually exercised

Real Chromium, real clicks, real network. Not mocked.

### `rpp-qa.mjs` — Super Admin feature control (7/7)

| Assertion | Proves |
|---|---|
| flag off: "With RPP" disabled | A coach cannot select RPP while the global switch is off |
| flag off: "Coming Soon" shown | The UI explains *why* rather than silently hiding the option |
| flag on: "With RPP" enabled | The Super Admin switch actually reaches the coach's screen |
| flag on: "Coming Soon" gone | |
| after refresh: "With RPP" still selected | The coach's choice persists |
| flag off again: control disabled again | Turning it off takes effect without a redeploy |
| re-enabled: "With RPP" selected **without coach action** | **The coach's stored choice survived a full disable/re-enable cycle.** This is the one that proves we never overwrite their configuration. |

Screenshots: `01-coach-flag-off.png` … `06-coach-reenabled.png`.

### `practice-qa.mjs` — Practice Mode assignment modal (4/4)

| Assertion | Result |
|---|---|
| 11-player: league max shown as 11 | pass |
| 11-player: every position dropdown offers a real choice | pass — **16 options**, previously 1 |
| 12-player: league max shown as 12 | pass |
| 12-player: every position dropdown offers a real choice | pass — 16 options |

This is the empty-dropdown defect. The fixture deliberately creates practice players
with **no** `practice_team_player_positions` rows, which is the exact condition that
produced it. The fix is a fallback to the league's offensive position catalog in
`MyTeamView.vue` / `OpponentTeamView.vue`.

Screenshots: `p-11-player-*.png`, `p-12-player-*.png`.

### `groups-qa.mjs` / `groups-qa-12.mjs` — group CRUD (6/6 each)

Run twice, once in an 11-player league and once in a 12-player league:

- group list renders for the right team
- a new group appears in the list
- the group survives a page reload
- an edit persists after save + reload
- **a rapid team switch settles on the team last asked for** — this is the race
  condition fixed by the request-sequence guards in `TeamGroups.vue`
- delete removes the group for good

Screenshots: `g-01-list.png` … `g-07-deleted.png`.

### `groups-phase4.mjs` — the disappearing-group fixes (13/13)

| Assertion | Result |
|---|---|
| an All tab is offered | pass |
| the list opens on the All tab | pass — opened on "All (2)" |
| the coach is told the group cannot be activated | pass |
| the message says how many players are missing | pass |
| a "Save as Inactive" option is offered | pass |
| the success message states the persisted status | pass |
| the saved group is visible **without changing tabs** | pass — this is the defect |
| the card shows the real persisted status | pass — shows "Inactive" |
| the inactive group survives a reload | pass |
| a full roster activates without a refusal | pass — "Group updated!" |
| the card now shows Active | pass — "Active Squad" |
| the Inactive tab still filters | pass — "Inactive (2)" |
| the test group is removed | pass |

Screenshots: `p4-01-refusal.png` … `p4-04-activated.png`.

---

## 3. Fixture reproducibility

The fixture is no longer hand-built. `scripts/seed-qa-fixture.php` creates it, and
it was verified in this run:

- **It works end to end.** The seeder was run from scratch, produced a new league,
  teams, players and game, and `practice-qa.mjs` then passed 4/4 against those ids
  without any manual step.
- **It is idempotent.** A second run created nothing (`+0 configured playing
  players`) and printed the same ids.
- **It refuses to run without `QA_COACH_EMAIL`**, exiting 2 with a pointer to the
  README.
- **It is additive and transactional.** It only INSERTs, it creates its own leagues,
  and any failure rolls the whole run back.

---

## 4. Known issues and honest caveats

**Frontend test suite — one pre-existing collection failure.** `onboardingTours.test.js`
never runs; it fails at import:

```
FAIL  src/constant/onboardingTours.test.js
TypeError: localStorage.getItem is not a function
 ❯ src/stores/sidebarStore.js:5:33
```

`sidebarStore.js` reads `localStorage` at module scope, before the jsdom environment
provides it. It predates this work, is unrelated to RPP, and is counted in the
baseline rather than fixed here. Every other suite passes:

```
Test Files  1 failed | 6 passed (7)
     Tests  65 passed (65)
```

**Backend — 68 pre-existing failures.** Not investigated or fixed; they are outside
this work's scope and were confirmed present before any change. A large share stem
from `Handler::customException` calling `DB::rollback()` on every API validation
failure, which unwinds the `DatabaseTransactions` wrapper the tests rely on. That is
described in `IMPLEMENTATION_REPORT.md` section 5.

**One assertion label was corrected during this run.** `groups-qa.mjs` and
`groups-qa-12.mjs` said "new group appears under the default (Active) tab". The
default tab is now **All**. The assertion itself was always correct — it checks the
group is listed — but the label was stale and would have misled the next reader. It
now reads "under the default tab".

**A first run of the 11-player practice test once failed** with "no Assign Offense
button", then passed on re-run with identical database state. Diagnosed as a
cold-first-load timing flake, not a regression. The script was hardened with an
explicit `waitFor({ state: 'visible' })` and has passed on every run since.

**What was NOT browser-tested:** the two candidate calculations (group RPP, matchup
advantage). They are not wired into any screen, so there is nothing to click. They
are covered by 18 + 2 backend tests instead, including a test that **fails if anyone
ever wires them in**.

---

## 5. Reproducing this run

See `qa/rpp/README.md` in the frontend repository for the environment variables, the
isolated Playwright install, and the exact commands. Playwright is installed outside
the repository on purpose: `package.json` and `package-lock.json` are untouched by
any of this QA work.
