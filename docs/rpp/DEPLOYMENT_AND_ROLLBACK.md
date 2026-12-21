# RPP Release — Deployment & Rollback

Prepared 2026-12-21. **Nothing has been committed, pushed, merged or deployed.**
All changes are uncommitted in the working trees described below, awaiting release
approval.

| | Backend | Frontend |
|---|---|---|
| Repository | `assistant-caoch` | `coach-vue` |
| Current branch | `main` @ `37131bd` | `master` @ `0ffaa1f` |
| Staging branch | `v3` | `v3` |
| Production branch | `main` | `master` |

Recommended path: **work tree → `v3` → verify on staging → `main`/`master`**.

---

## 1. Changed files

### Backend — modified (11)

```
 app/Exceptions/Handler.php                         | 17 ++++
 app/Http/Controllers/Api/BenchPlayerController.php | 12 ++-
 app/Http/Controllers/Api/LeagueController.php      | 12 +++
 app/Http/Controllers/Api/MatchPlaysController.php  |  5 +-
 app/Http/Controllers/Api/SuggestionController.php  | 30 ++++++-
 app/Http/Controllers/TeamGroupController.php       | 96 ++++++++++++++++++--
 app/Models/PersionalGrouping.php                   | 39 +++++++--
 app/Services/PlayRppScoreCalculator.php            | 46 ++++++++++-
 routes/api.php                                     | 10 +++
 routes/web.php                                     |  9 ++
 tests/Feature/TeamGroupControllerTest.php          | 21 ++++-
 11 files changed, 271 insertions(+), 26 deletions(-)
```

### Backend — new

```
app/Http/Controllers/AdminFeatureSettingsController.php
app/Http/Controllers/Api/FeatureFlagController.php
app/Services/RppFeature.php
app/Services/GroupRppCalculator.php              # inactive candidate
app/Services/MatchupAdvantageCandidate.php       # inactive candidate
resources/views/admin/features/settings.blade.php
scripts/seed-qa-fixture.php                      # QA only, not loaded at runtime
docs/rpp/                                        # this documentation set
tests/Feature/RppFeatureFlagTest.php
tests/Feature/RppValueResolutionTest.php
tests/Feature/TeamGroupStatusGuardTest.php
tests/Feature/GroupRppCalculatorTest.php
tests/Feature/CandidateScoringIsolationTest.php
tests/Feature/SuggestionLeagueScopeTest.php
tests/Feature/TeamGroupOwnershipTest.php
```

### Frontend — modified (10)

```
 src/components/AppSidebar.vue                      |  29 +-
 src/components/MatchStart/HeadScoreboard.vue       |   6 +-
 src/components/MatchStart/Position/MyTeamView.vue  |  31 +-
 src/components/MatchStart/Position/OpponentTeamView.vue | 30 +-
 src/components/MatchStart/Scoreboard.vue           |   8 +-
 src/components/MatchStart/SystemSuggestion.vue     |   5 +-
 src/components/PlaySuggestion/PlaySuggestion.vue   |  11 +-
 src/components/UploadedPlay/SuggestionPlayCard.vue |  24 +-
 src/views/League/LeagueSettings.vue                |  52 +-
 src/views/PreSeasonMode/TeamGroups.vue             | 127 +-
 10 files changed, ~96 insertions net
```

### Frontend — new

```
src/composables/useFeatureFlags.js
src/views/League/LeagueSettings.test.js
src/views/PreSeasonMode/TeamGroups.test.js
qa/rpp/                                          # Playwright scripts + screenshots
```

### Deliberately NOT part of this release

| Path | Why |
|---|---|
| `package-lock.json` (frontend) | `npm install` on this machine expanded ~2,100 lines of **peer-dependency** entries. `package.json` is untouched and `vite` is unchanged at 6.3.5. Reverted to `HEAD`; a copy of the churned file is kept outside the repo. **Do not ship it.** |
| `dev-start.sh` (backend) | A local convenience script (Linux equivalent of the existing `dev-start.bat`) written at the start of this work. Harmless, unrelated to RPP. Ship it or drop it, your call — it changes nothing at runtime. |
| `uploads/public/**` (backend) | Pre-existing untracked runtime uploads. Not produced by this work. |

---

## 2. Migrations

**This release adds no migrations.**

It does depend on one that is already in `main`:

```
2026_11_29_000002_create_system_settings_table
```

**Verify it has run on the target before deploying:**

```bash
php artisan migrate:status | grep system_settings
```

Expected: `... Ran`. If it shows `Pending`, run `php artisan migrate --force`. If the
table is missing at runtime, `RppFeature::enabled()` throws and RPP screens break.

**No seeder is required, and none should be run.**

An earlier version of this document asked for `SuperAdminRoleSeeder`. That was wrong
and it is what made the RPP settings page return 403 on staging. The page is gated by
the administration panel's own `admin.panel` middleware, which resolves to
`User::canAccessAdminPanel()`:

- the platform-level `super_admin` Spatie role, **or**
- an address listed in `config('admin_panel.emails')` (`ADMIN_PANEL_EMAILS`,
  default `human@admin.com`).

The second arm is what the live panel runs on. Any account that can already open the
administration panel can open Feature Settings; no new role, permission or account is
needed.

> Access cannot be decided from `users.role`: that column is an enum of coaching
> types with no administrator value, defaulting to `head_coach`. Nor from
> permissions: `head_coach` is seeded with Spatie's `'*'` wildcard, so a
> `permission:` gate passes every coach.

**The same correction was applied to the pre-existing administrative routes** that
carried `role:super_admin` and were therefore unreachable on any environment without
that role: the five subscription web screens, the four subscription API routes, the
pending-signup approval endpoint, and the Subscription Management sidebar item.

> **One prerequisite to check before deploying.** `/api/approve-user/{id}` gained
> `ensure.active`, matching every other administrative API route — without it a
> suspended or unapproved administrator could still approve signups and fire their
> verification emails. `ensure.active` requires `users.status = 'approved'`. Confirm
> the administrator account's status before deploying:
>
> ```sql
> SELECT id, email, status FROM users WHERE email = 'human@admin.com';
> ```
>
> If it is anything but `approved`, say so rather than changing it — removing
> `ensure.active` from that one route is a one-line revert.

---

## 3. Environment configuration

**No new environment variables.** Nothing in `.env` needs to change.

The feature state lives in the database (`system_settings.rpp_feature_enabled`), not
in config, so it can be flipped without a redeploy.

The `QA_*` variables referenced in `qa/rpp/README.md` are for the local browser tests
only and must **never** be set on a server.

---

## 4. Backend deploy

```bash
cd /path/to/assistant-caoch

# 1. take the rollback reference FIRST
git rev-parse HEAD > /tmp/rpp-rollback-backend.txt
cat /tmp/rpp-rollback-backend.txt

# 2. back up the database
mysqldump -u <user> -p <database> > ~/db-backups/pre-rpp-$(date +%Y%m%d-%H%M%S).sql

# 3. pull
git fetch origin && git checkout v3 && git pull origin v3

# 4. dependencies (composer.json is unchanged, but run it for a clean autoload)
composer install --no-dev --optimize-autoloader

# 5. verify the dependency migration (no seeder is needed)
php artisan migrate:status | grep system_settings

# 6. clear and rebuild caches  (routes/api.php and routes/web.php changed —
#    route:clear is NOT optional)
php artisan route:clear
php artisan config:clear
php artisan view:clear
php artisan cache:clear
php artisan route:cache
php artisan config:cache
php artisan view:cache

# 7. restart the queue workers so they pick up the new code
php artisan queue:restart
```

> `queue:restart` signals workers to exit after their current job; your process
> manager restarts them. If you run workers under supervisor, confirm they came
> back: `sudo supervisorctl status`.

> **`route:clear` before `route:cache`.** Both route files gained entries. A stale
> route cache means the new endpoints 404 and the admin page is unreachable.

---

## 5. Frontend deploy

```bash
cd /path/to/coach-vue

git rev-parse HEAD > /tmp/rpp-rollback-frontend.txt
git fetch origin && git checkout v3 && git pull origin v3

# package.json is unchanged; use the committed lockfile
npm ci

npm run build

# publish dist/ exactly as your current process does
```

Then **hard-refresh** or invalidate the CDN. Coaches on a cached bundle will not see
the feature-flag logic and will keep hitting the old defaults.

---

## 6. Post-deployment verification

Run in order. Stop at the first failure and roll back.

| # | Check | Expected |
|---|---|---|
| 1 | `php artisan route:list \| grep -E 'feature-flags\|admin/features'` | 4 routes listed. **Note:** `route:list` boots every service provider and throws `Stripe\Exception\InvalidArgumentException: $config must be a string or an array` if the Stripe key is unset. That is pre-existing and unrelated to this release — but if it fires, skip to check 2, which proves registration just as well. |
| 2 | `GET /api/feature-flags` as any signed-in user | `200`, `rpp_feature_enabled: false` |
| 3 | `GET /api/admin/features` as a coach | `403` (**not** 500 — this is the `Handler` fix) |
| 4 | `GET /api/admin/features` as the panel administrator | `200` |
| 5 | Open `/admin/features` as the panel administrator | Page renders, toggle shows **off**, and a **Feature Settings** item appears in the sidebar |
| 6 | Open League Settings as a coach | RPP option disabled, "Coming Soon" shown |
| 6b | Open `/admin/subscriptions` as the panel administrator | Page renders; **Subscription Management** appears in the sidebar |
| 6c | `GET /api/admin/subscriptions/settings` as the panel administrator | `200` |
| 6d | `GET /api/approve-user/1` as a coach | `403` |
| 7 | `GET /api/leagues/{id}/get-suggested-plays` for a league you do **not** own | `403` |
| 8 | `GET /api/team-groups?team_id={id}` for a team you do **not** own | `403` |
| 9 | Pre-Season → Groups | Opens on the **All** tab; existing groups all visible |
| 10 | Save an incomplete group as Active | Refusal naming the shortfall + "Save as Inactive" |
| 11 | Practice Mode → assign a player | Position dropdown has real options, not one |
| 12 | A match that previously scored | Scores unchanged |
| 13 | Laravel log | No new `ERROR` entries |

Checks 7 and 8 are the security fixes. **Do not sign the release off without
running them.**

Leave the RPP flag **off**. Turning it on is a separate, deliberate action after the
business decisions in `BUSINESS_RULES_PENDING.md` are made.

---

## 7. Rollback

Nothing in this release writes to or alters existing customer data, so rollback is a
code-only operation. **The database backup is a precaution, not an expected step.**

### Backend

```bash
cd /path/to/assistant-caoch
git checkout $(cat /tmp/rpp-rollback-backend.txt)
composer install --no-dev --optimize-autoloader
php artisan route:clear && php artisan config:clear && php artisan view:clear && php artisan cache:clear
php artisan route:cache && php artisan config:cache && php artisan view:cache
php artisan queue:restart
```

### Frontend

```bash
cd /path/to/coach-vue
git checkout $(cat /tmp/rpp-rollback-frontend.txt)
npm ci && npm run build
# redeploy dist/, then invalidate the CDN
```

### No migration to reverse

There is nothing to `migrate:rollback`. Do **not** run it — it would undo unrelated
migrations from earlier releases.

### The one row this release may create

If a Super Admin used the toggle before you rolled back, a row exists in
`system_settings`. It is inert on the old code. Remove it only if you want to:

```sql
DELETE FROM system_settings WHERE `key` = 'rpp_feature_enabled';
```

### Faster than a rollback

If the only problem is RPP behaviour, **turn the flag off** instead of rolling back.
It takes effect immediately, with no deploy, and leaves the security fixes in place.
Those fixes are the most valuable part of this release and you do not want to lose
them to an RPP-shaped problem.

---

## 8. Risk notes

| Risk | Severity | Mitigation |
|---|---|---|
| Stale route cache → new endpoints 404 | High, very likely if skipped | `route:clear` before `route:cache` (step 6) |
| Ownership guards refuse legitimate traffic | Medium | Audit block 14 finds cross-team group references **before** deploy. See `PRODUCTION_AUDIT_RUNBOOK.md`. |
| `abort(403)` now returns 403 instead of 500 | Low | A client that special-cased 500 would need updating. No known consumer does. |
| Groups list defaults to All instead of Active | Low, cosmetic | Intentional — it is the fix for groups appearing to vanish |
| Scores change on games that scored 0 | Low, intended | Only games that were broken. Audit blocks 8 and 9 quantify it in advance. |
| Candidate calculations leak into scoring | None | `CandidateScoringIsolationTest` fails the build if they are ever wired in |
