# RPP Admin Control & Group Management — Implementation Report

Status: **implemented locally, tested, awaiting release approval.**
Backend repo: `assistant-caoch` · Frontend repo: `coach-vue`
Last updated: 2026-12-21

---

## 1. What this work covers

Four things were asked for and four things were built:

1. A Super Admin **global on/off switch for RPP**, default **OFF**, enforced on both
   the server and the UI.
2. Fixes for **groups that disappeared** after being saved.
3. Fixes to **how a player's RPP rating is resolved**, which is why 36 of 38 games
   scored zero.
4. Two **candidate** calculations (group-level RPP, matchup advantage) that are
   written and tested but deliberately **not wired into scoring** — they need a
   product decision first. See `BUSINESS_RULES_PENDING.md`.

Five **pre-existing security defects** were also found during the final review and
fixed. They are listed in section 5 and they are the most important part of this
release.

---

## 2. The RPP feature flag

### How it works

`system_settings` holds one row, key `rpp_feature_enabled`. It defaults to `false`,
so **RPP is off until a Super Admin turns it on**.

All reads and writes go through one class, `app/Services/RppFeature.php`, so there is
a single source of truth:

| Method | Answers |
|---|---|
| `enabled()` | Is the global switch on? |
| `storedModeFor($league)` | What did the coach choose for this league? (ignores the flag) |
| `effectiveModeFor($league)` | What should actually happen? (flag wins) |
| `activeFor($league)` / `activeForMatch($id)` / `activeForLeagueId($id)` | Convenience wrappers |

**Precedence: the global flag beats the per-league setting.** A league configured for
`with_rpp` behaves as `without_rpp` while the flag is off. The coach's stored choice
is *preserved*, not overwritten, so turning the flag back on restores every league to
what its coach picked.

### Where it is enforced

Server side:

- `Api/LeagueController` — rejects an attempt to save `with_rpp` while the flag is off
  (422, not a silent downgrade).
- `Api/SuggestionController` — skips RPP bench loading entirely when inactive.
- `Api/MatchPlaysController` — skips RPP scoring when inactive.
- `Api/BenchPlayerController` — resolves ratings through `RppFeature`.

Client side, via `src/composables/useFeatureFlags.js`:

- `LeagueSettings.vue` hides the RPP mode selector.
- `AppSidebar.vue`, `Scoreboard.vue`, `HeadScoreboard.vue`, `SystemSuggestion.vue`
  read `effectiveRppMode(league)`.

> **Previously** those four screens defaulted a `NULL` configuration to `'with_rpp'`
> while the settings screen forced `'without_rpp'`. That disagreement is gone.

If the flag endpoint fails, the composable resolves to `false` — it fails **closed**.

### Admin UI

- `GET|PUT /admin/features` (web, Blade) — `auth` + `admin.panel`
- `GET|PUT /api/admin/features` (API) — `auth:sanctum` + `ensure.active` + `admin.panel`
- `GET /api/feature-flags` — any signed-in user, read-only

A **Feature Settings** item appears in the admin sidebar for anyone the panel already
admits.

> **How an administrator is actually authorized here.** `admin.panel` is
> `EnsureAdminPanelAccess`, which calls `User::canAccessAdminPanel()`: the
> platform-level `super_admin` Spatie role, **or** an address listed in
> `config('admin_panel.emails')` (`ADMIN_PANEL_EMAILS`, default `human@admin.com`).
> The second arm is what the live panel runs on.
>
> This was got wrong first time. The page was gated on `role:super_admin`, copying
> the subscription screens. `super_admin` is created by `SuperAdminRoleSeeder`, which
> had never run on staging, so the role did not exist and the check refused
> **everyone, the real administrator included** — a 403 on a page that should have
> opened. The fix is to use the gate the rest of the panel already uses, not to seed
> a role.
>
> **Why not a permission check:** `head_coach` holds Spatie's `'*'` wildcard
> permission, so a `permission:` middleware check passes for *every* coach.
> **Why not `users.role`:** that column is an enum of coaching types with no
> administrator value, defaulting to `head_coach`. Every guard in this work is
> therefore either `admin.panel` or an explicit ownership check.

---

## 3. Group management fixes

### The disappearing-group defect

Saving a group with an incomplete roster used to set its status to something other
than what the coach asked for, and the list only showed `active` groups — so the
group vanished.

What changed:

- `TeamGroupController::guardRequestedStatus()` — if a coach **explicitly** asks for
  `active` and the roster is not full, the save is **refused** with a clear message
  naming the shortfall ("It has 9 of 11: add 2 more players."). The status is never
  silently changed.
- If no status was sent at all, the controller's historic default (`inactive` for an
  incomplete roster) still applies. This distinction matters: two existing tests
  depended on it.
- `TeamGroups.vue` now offers **"Save as Inactive"** when that 422 arrives, re-sends
  with `inactive`, and reports `Saved as Inactive.`
- The list gained an **All** tab (now the default) plus Active / Inactive / Draft.
- Cards show the **actual persisted status**, including `No status set` for the
  legacy `NULL` rows.
- `PersionalGrouping::normalizeStatus()` / `statusIsActive()` centralise status
  reading. **Existing `NULL` rows are not rewritten** — that is a product decision.

Player assignments are untouched by a refused save; the request never reaches the
write path.

---

## 4. Why 36 of 38 games scored zero

### Root cause

`PlayRppScoreCalculator` read the rating from the **bench row only**. Two things went
wrong with that:

1. A blank bench rating was treated as the number **zero**, so "we have no rating" and
   "this player is rated 0" were indistinguishable. A zero defensive rating makes the
   formula return 0.
2. Migration `2026_01_14_160520` added the `rpp` column but **never backfilled** the
   older `ofp` column. Across 3,200 roster rows the two are never both populated:

   | table | `ofp` only | `rpp` only | both |
   |---|---|---|---|
   | `team_players` | 803 | 272 | 0 |
   | `practice_team_players` | 4 | 266 | 0 |

   So any player rated before that migration was invisible to the engine.

### The fix

`RppFeature::effectivePlayerRpp()` now tries, in order: the bench row's `rpp`, the
roster player's `rpp`, the roster player's legacy `ofp`. It returns `null` — not 0 —
when no source holds a value, and distinguishes that from a genuine recorded 0.

`PlayRppScoreCalculator` carries a `has_insufficient_rpp_data` flag through to the
API, and `SuggestionPlayCard.vue` renders `Score : no rating data` instead of a
misleading `Score : 0`.

### Measured effect, local database

```
BEFORE (bench rpp only)             -> scoreable games = 2    always-zero = 36
AFTER  (+ roster rpp, + legacy ofp) -> scoreable games = 6    always-zero = 32
```

**The remaining 32 are a genuine data-entry gap** — those games have players with no
rating anywhere. No ratings were fabricated and no historical zero was overwritten.
`PRODUCTION_AUDIT_RUNBOOK.md` tells you how to measure the same thing on production.

### The scoring formula was deliberately left alone

The formula is `diff = off - def; ratio = diff / def; score = diff * ratio`, i.e.
**`diff² / def`**. It was traced to commit `21a3eee` (10 Feb 2026, message "push wrk")
and is byte-for-byte unchanged since, including the original author's own comment
`$ratio = 0; // or 1, depending on your game logic`.

Squaring destroys the sign. On the real 0–10 scale:

| scenario | off | def | current score |
|---|---|---|---|
| far ahead | 9 | 3 | 12 |
| **far behind** | 3 | 9 | **4** |
| slightly ahead | 6 | 5 | **0.2** |
| evenly matched | 5 | 5 | 0 |
| no defensive data | 5 | 0 | 0 |

A badly mismatched play ranks **20× higher** than a genuinely favourable one. This is
almost certainly not intended — but the intended curve was never written down, so
changing it is a product decision, not a bug fix. Options and worked numbers are in
`BUSINESS_RULES_PENDING.md`.

---

## 5. Security defects found and fixed

All five pre-existing. Each was reproduced against the running application before the
fix and re-verified after. **These are the strongest reason to ship.**

| # | Defect | Evidence | Fix |
|---|---|---|---|
| 1 | `GET /api/leagues/{league}/get-suggested-plays` ignored the URL's league and scoped on the request **body**, so any coach could read any league's plays | A test coach owning only one league retrieved 3 plays from a league owned by a different user | `LeagueOwnership::assertLeagueOwnedByHeadCoach()`; the URL segment is now authoritative |
| 2 | `GET /api/leagues/{id}/rpp-mode` exposed any league's configuration | Confirmed by direct request | Ownership guard |
| 3 | `TeamGroupController` had **no ownership check on any endpoint** — a signed-in user could list, rename and **delete** another team's groups | A second user renamed a group to "HIJACKED" (200) and then deleted it (200) | `assertTeamIsOwned()` / `assertGroupIsOwned()` on `index`, `store`, `update`, `destroy`, `players`, `importToGame` |
| 4 | `importToGame` accepted group ids belonging to other teams | Code review | Mismatched ids are skipped and reported |
| 5 | `abort(403)` returned **HTTP 500** to every API client | `Handler`'s status map had no `HttpException` branch | `Handler.php` now honours `HttpExceptionInterface::getStatusCode()` |

> The probes in #3 were run against a group created for QA (id 109), never against
> data that mirrors a customer's.

Post-fix verification: list / rename / delete / players by a non-owner all return
**403** and the group is intact; the owner still gets **200**; 404 and 401 behave as
before.

### Known issue left in place, deliberately

`Handler::customException` calls `DB::rollback()` on **every** API validation failure.
In tests this unwinds the `DatabaseTransactions` wrapper. It is pre-existing, outside
this work's scope, and changing it would alter error handling for the whole API.
Flagged here rather than fixed.

---

## 6. Candidate calculations — built, tested, NOT active

Two services exist and are covered by tests but are **not referenced** by any
controller, route, or the scoring calculator. `tests/Feature/CandidateScoringIsolationTest.php`
scans `app/Http`, `app/Services/PlayRppScoreCalculator.php`, `app/Support` and
`routes` on every test run and **fails if either is ever wired in** without that test
being updated.

- `GroupRppCalculator` — mean rating of a group's rated members, 0–10, scoped to the
  group's own team. Reports `assigned_players`, `rated_players`, `rating_coverage`,
  `fully_rated`, and an explicit `insufficient_reason`.
- `MatchupAdvantageCandidate` — signed `offensiveAverageRpp − defensiveAverageRpp`,
  range −10…+10, `null` when either side is unrated.

Both need approval before activation. See `BUSINESS_RULES_PENDING.md`.

---

## 7. Test coverage added

Backend (`php artisan test`):

| File | Tests |
|---|---|
| `RppFeatureFlagTest` | 15 |
| `RppValueResolutionTest` | 16 |
| `TeamGroupStatusGuardTest` | 12 |
| `GroupRppCalculatorTest` | 18 |
| `CandidateScoringIsolationTest` | 2 |
| `SuggestionLeagueScopeTest` | 5 |
| `TeamGroupOwnershipTest` | 7 |

Frontend (`npx vitest run`): `LeagueSettings.test.js` (6), `TeamGroups.test.js` (6).

Browser (Playwright, 5 scripts, 36 assertions) — see `QA_REPORT.md`.

`tests/Feature/TeamGroupControllerTest.php` was modified: its fixtures created a team
under a hardcoded `league_id => 1` owned by nobody, which the new ownership guards
correctly refused. The fixtures now create a league owned by the test user. **The
guards were not weakened to accommodate the tests.**

---

## 8. Files changed

See `DEPLOYMENT_AND_ROLLBACK.md` for the exact list and the deployment procedure.
