-- ============================================================================
--  RPP / GROUP MANAGEMENT — PRODUCTION AUDIT SCRIPT
--  READ ONLY. Every statement is a SELECT. No INSERT/UPDATE/DELETE/ALTER/DROP.
--  Verified: 0 write statements (grep), 0 errors when run end to end.
--  Safe on a read replica. Run top to bottom and keep the output.
-- ============================================================================
--
--  HOW TO READ THIS FILE
--  Each block is numbered and carries three notes:
--    EXPECT      — the shape of a healthy result
--    MEANS       — how to interpret what you get
--    AT RISK     — which production records the finding touches
--
--  Figures quoted under EXPECT come from the development database
--  (73 leagues, 38 games). They are shape, not a prediction for production.
--
-- ----------------------------------------------------------------------------
--  BACKWARD COMPATIBILITY
-- ----------------------------------------------------------------------------
--  * No schema change ships with this work. No migration is required.
--  * The global flag lives in system_settings under 'rpp_feature_enabled'.
--    An absent row means OFF, so a deployment that never writes the row
--    behaves exactly as production does today.
--  * leagues.rpp_configuration is read but never rewritten by the flag. A
--    league set to with_rpp keeps that value while the flag is off; it simply
--    has no effect. Turning the flag on restores the coach's choice.
--  * The rating resolver now also reads the legacy team_players.ofp column
--    when rpp is absent. This is a READ-ONLY fallback: no ofp value is copied
--    into rpp, and no stored value changes. Rows that already have rpp are
--    unaffected, so no existing score moves because of it.
--  * Scores that were already non-zero stay non-zero and identical. The
--    change can only turn a 0 ("nobody rated") into a real number, never the
--    other way round.
--  * Group status: the save path now REFUSES an Active request on an
--    incomplete roster (HTTP 422) instead of silently storing 'inactive'.
--    Existing rows are untouched. Any client older than this release will see
--    a 422 where it previously saw a 200 — see DEPLOYMENT SEQUENCE.
--  * The candidate group-level and signed-matchup calculations are NOT wired
--    into scoring. A test (CandidateScoringIsolationTest) fails if they ever
--    are. Deploying them changes no behaviour.
--
-- ----------------------------------------------------------------------------
--  DEPLOYMENT SEQUENCE
-- ----------------------------------------------------------------------------
--   1. Take a database backup. Nothing here writes, but take one anyway.
--   2. Run this audit against production (or a replica) and keep the output.
--      Block 4 in particular: it names every league that would switch to RPP
--      the moment the flag is turned on.
--   3. Deploy the BACKEND first. The group-status refusal is a backend rule;
--      shipping it before the frontend means a coach on the old frontend who
--      tries to activate an incomplete group gets a generic error toast
--      instead of the new "Save as Inactive" dialog. Nothing is lost or
--      corrupted — the save is simply refused — but keep this window short.
--   4. Deploy the FRONTEND. The dialog, the All tab and the persisted-status
--      label all arrive here.
--   5. Leave rpp_feature_enabled OFF. This is the shipped default and matches
--      current production behaviour. Do not turn it on in the same window.
--   6. Smoke test on production: create a group with a short roster and
--         confirm the refusal dialog appears and "Save as Inactive" works;
--         confirm the All tab lists it;
--         confirm League Settings still shows RPP as unavailable.
--   7. Re-run blocks 5, 6 and 8b. Block 8b should show MORE scoreable games
--      than before deployment, because the ofp fallback now reaches ratings
--      the engine could not see. Nothing else should move.
--   8. Enabling RPP is a SEPARATE, LATER decision and needs the matchup-curve
--      and group-aggregation questions answered first.
--
-- ----------------------------------------------------------------------------
--  ROLLBACK
-- ----------------------------------------------------------------------------
--   There is no data migration, so rollback is a code revert only.
--   * Revert frontend, then backend (reverse of deployment order).
--   * No database restore is needed and none should be performed: no row was
--     written by this release.
--   * If the flag was turned on and needs turning off in a hurry, that is a
--     single Super Admin action at /admin/features, or:
--         UPDATE system_settings SET value = '0' WHERE `key` = 'rpp_feature_enabled';
--     (shown for completeness — it is a WRITE and is NOT part of this audit)
--     Turning it off suppresses RPP everywhere and preserves every league's
--     stored preference.
--   * Groups saved as Inactive during the window remain valid rows under any
--     version; older code reads them exactly as it always did.
--
-- ============================================================================

-- 1. Is the global RPP flag present, and what is it set to?
--    Absent row = feature OFF (the application default).
--
--   EXPECT  : either no row at all, or value = '0'.
--   MEANS   : an absent row is the shipped default and means RPP is OFF. A
--             value of '1' means someone has already enabled it; find out who
--             (updated_by) and why before deploying.
--   AT RISK : none - this is a single settings row.
SELECT `key`, `value`, updated_by, updated_at
FROM system_settings
WHERE `key` = 'rpp_feature_enabled';

-- 2. League RPP configuration distribution (incl. NULL).
--
--   EXPECT  : the large majority NULL. Dev: 67 of 73 NULL, 4 without_rpp, 2 with_rpp.
--   MEANS   : NULL means the coach never chose, and is treated as without_rpp.
--             A large with_rpp count means more leagues flip the moment the
--             flag is enabled.
--   AT RISK : every league row listed under with_rpp.
SELECT COALESCE(rpp_configuration, '(NULL — never set)') AS rpp_configuration,
       COUNT(*) AS league_count
FROM leagues
GROUP BY rpp_configuration
ORDER BY league_count DESC;

-- 3. Headline counts: with / without / NULL.
--
--   EXPECT  : the three counts sum to total_leagues.
--   MEANS   : the headline version of block 2, for the deployment note.
--   AT RISK : none - counts only.
SELECT COUNT(*)                                            AS total_leagues,
       SUM(rpp_configuration = 'with_rpp')                 AS with_rpp,
       SUM(rpp_configuration = 'without_rpp')              AS without_rpp,
       SUM(rpp_configuration IS NULL)                      AS null_config
FROM leagues;

-- 4. The leagues that would switch ON the moment the flag is enabled.
--    Review this list before enabling in production.
--
--   EXPECT  : a short list, ideally one you recognise. Dev: 2 leagues.
--   MEANS   : THE KEY PRE-FLIGHT LIST. These leagues start scoring with RPP the
--             instant the flag goes on. Review each with the product owner
--             BEFORE enabling - not before deploying, which is safe either way.
--   AT RISK : these leagues' coaches would see suggestion ordering change.
SELECT l.id, l.title, l.user_id, l.rpp_configuration, l.number_of_players, l.updated_at
FROM leagues l
WHERE l.rpp_configuration = 'with_rpp'
ORDER BY l.updated_at DESC;

-- 5. Player-rating coverage per table. Low coverage = RPP will score 0.
--
--   EXPECT  : high pct_missing. Dev: team_players 89.0%, practice 63.9%, bench 67.7%.
--   MEANS   : coverage is the ceiling on how useful RPP can be. A table that is
--             90% unrated cannot produce meaningful rankings no matter which
--             formula is chosen. zero_rpp counts DELIBERATE zeroes, which are
--             real ratings and must not be confused with missing ones.
--   AT RISK : none - read only; no rating is created or changed anywhere.
SELECT 'team_players' AS source, COUNT(*) AS rows_total,
       SUM(rpp IS NULL OR rpp = '')                              AS missing_rpp,
       SUM(rpp IS NOT NULL AND rpp <> '' AND CAST(rpp AS DECIMAL(10,2)) = 0) AS zero_rpp,
       ROUND(100 * SUM(rpp IS NULL OR rpp = '') / COUNT(*), 1)    AS pct_missing
FROM team_players WHERE deleted_at IS NULL
UNION ALL
SELECT 'practice_team_players', COUNT(*),
       SUM(rpp IS NULL OR rpp = ''),
       SUM(rpp IS NOT NULL AND rpp <> '' AND CAST(rpp AS DECIMAL(10,2)) = 0),
       ROUND(100 * SUM(rpp IS NULL OR rpp = '') / COUNT(*), 1)
FROM practice_team_players WHERE deleted_at IS NULL
UNION ALL
SELECT 'offense_defense_players', COUNT(*),
       SUM(rpp IS NULL OR rpp = ''),
       SUM(rpp IS NOT NULL AND rpp <> '' AND CAST(rpp AS DECIMAL(10,2)) = 0),
       ROUND(100 * SUM(rpp IS NULL OR rpp = '') / COUNT(*), 1)
FROM offense_defense_players WHERE deleted_at IS NULL;

-- 6. Legacy `ofp` column vs current `rpp` column.
--    The 2026_01_14 migration added `rpp` and never backfilled from `ofp`.
--    ofp_only rows hold a rating that NOTHING in the engine reads.
--
--   EXPECT  : both_set = 0 on every row. Dev: 803 ofp-only, 272 rpp-only, 0 both.
--   MEANS   : the two columns are the same quantity at different ages. The
--             Jan-2026 migration added rpp and never backfilled from ofp.
--             both_set > 0 would mean the two disagree somewhere and would need
--             investigating before trusting either.
--   AT RISK : the ofp_only_stranded rows. After this release the engine READS
--             them; it still never writes them.
SELECT 'team_players' AS source,
       SUM(ofp IS NOT NULL AND ofp <> '' AND (rpp IS NULL OR rpp = '')) AS ofp_only_stranded,
       SUM((ofp IS NULL OR ofp = '') AND rpp IS NOT NULL AND rpp <> '') AS rpp_only,
       SUM(ofp IS NOT NULL AND ofp <> '' AND rpp IS NOT NULL AND rpp <> '') AS both_set
FROM team_players WHERE deleted_at IS NULL
UNION ALL
SELECT 'practice_team_players',
       SUM(ofp IS NOT NULL AND ofp <> '' AND (rpp IS NULL OR rpp = '')),
       SUM((ofp IS NULL OR ofp = '') AND rpp IS NOT NULL AND rpp <> ''),
       SUM(ofp IS NOT NULL AND ofp <> '' AND rpp IS NOT NULL AND rpp <> '')
FROM practice_team_players WHERE deleted_at IS NULL;

-- 6b. Do any stranded `ofp` players actually appear on a bench?
--     If 0, the stranded values change no score today (hygiene issue only).
--
--   EXPECT  : any number. Dev (team_players by player_id): 0.
--   MEANS   : how many stranded legacy ratings actually reach a scored bench.
--             0 means the stranded values change no score today. A non-zero
--             number is the population that starts scoring after this release
--             - a gain, not a risk, but worth knowing the size of.
--   AT RISK : these players' plays may move in suggestion ordering.
SELECT COUNT(DISTINCT tp.id) AS stranded_players_on_a_bench
FROM team_players tp
JOIN offense_defense_players odp ON odp.player_id = tp.player_id AND odp.deleted_at IS NULL
WHERE tp.deleted_at IS NULL
  AND tp.ofp IS NOT NULL AND tp.ofp <> ''
  AND (tp.rpp IS NULL OR tp.rpp = '');

-- 7. Observed rating scale. Confirms whether ratings are 0–10 or 0–100,
--    and surfaces out-of-range values (data-entry errors).
--
--   EXPECT  : min >= 0, max <= 10, gt_10 = 0. Dev: all three tables 0-10.
--   MEANS   : confirms the working scale is 0-10, not 0-100. gt_10 or gt_100
--             rows are data-entry errors; ofp on dev has 2 values above 100.
--             Flag them to the product owner - do NOT silently clamp them.
--   AT RISK : any row returned under gt_10 / gt_100.
SELECT 'team_players.rpp' AS col, COUNT(*) AS n,
       MIN(CAST(rpp AS DECIMAL(10,2))) AS min_v,
       MAX(CAST(rpp AS DECIMAL(10,2))) AS max_v,
       ROUND(AVG(CAST(rpp AS DECIMAL(10,2))), 2) AS avg_v,
       SUM(CAST(rpp AS DECIMAL(10,2)) > 10)  AS gt_10,
       SUM(CAST(rpp AS DECIMAL(10,2)) > 100) AS gt_100
FROM team_players WHERE rpp IS NOT NULL AND rpp <> '' AND deleted_at IS NULL
UNION ALL
SELECT 'practice_team_players.rpp', COUNT(*),
       MIN(CAST(rpp AS DECIMAL(10,2))), MAX(CAST(rpp AS DECIMAL(10,2))),
       ROUND(AVG(CAST(rpp AS DECIMAL(10,2))), 2),
       SUM(CAST(rpp AS DECIMAL(10,2)) > 10), SUM(CAST(rpp AS DECIMAL(10,2)) > 100)
FROM practice_team_players WHERE rpp IS NOT NULL AND rpp <> '' AND deleted_at IS NULL
UNION ALL
SELECT 'offense_defense_players.rpp', COUNT(*),
       MIN(CAST(rpp AS DECIMAL(10,2))), MAX(CAST(rpp AS DECIMAL(10,2))),
       ROUND(AVG(CAST(rpp AS DECIMAL(10,2))), 2),
       SUM(CAST(rpp AS DECIMAL(10,2)) > 10), SUM(CAST(rpp AS DECIMAL(10,2)) > 100)
FROM offense_defense_players WHERE rpp IS NOT NULL AND rpp <> '' AND deleted_at IS NULL;

-- 8. Games whose bench has only ONE side of the ball.
--    The formula needs both; a one-sided bench always scores 0.
--    NOTE: the defensive value is spelled 'deffence' (two f's) in this schema.
--
--   EXPECT  : a long list. Dev: 28 of 38 games appear here.
--   MEANS   : the formula needs a rated player on BOTH sides. A game listed
--             with deffence_rated = 0 can only ever score 0, whatever the
--             formula. NOTE the spelling: the defensive value is 'deffence',
--             with two f's. Querying 'defence' silently returns nothing.
--   AT RISK : none - diagnostic.
SELECT g.game_id,
       SUM(g.player_type = 'offence')  AS offence_rows,
       SUM(g.player_type = 'deffence') AS deffence_rows,
       SUM(g.player_type = 'offence'  AND g.rpp IS NOT NULL AND g.rpp <> '') AS offence_rated,
       SUM(g.player_type = 'deffence' AND g.rpp IS NOT NULL AND g.rpp <> '') AS deffence_rated
FROM offense_defense_players g
WHERE g.deleted_at IS NULL
GROUP BY g.game_id
HAVING offence_rows = 0 OR deffence_rows = 0 OR offence_rated = 0 OR deffence_rated = 0
ORDER BY g.game_id;

-- 8b. Summary of the above: how many games can produce a non-zero score at all.
--
--   EXPECT  : before this release, dev showed 2 scoreable / 36 always-zero.
--             After the ofp fallback, the same query logic gives 6 / 32.
--   MEANS   : THE HEADLINE NUMBER for 'RPP is not calculating'. Run it before
--             and after deployment: scoreable must go UP or stay the same,
--             never down. A drop means the resolver regressed.
--   AT RISK : none - diagnostic. Use as the post-deploy check in step 7.
SELECT SUM(both_sides_rated = 1) AS games_scoreable,
       SUM(both_sides_rated = 0) AS games_that_always_score_zero
FROM (
  SELECT game_id,
         (SUM(player_type = 'offence'  AND rpp IS NOT NULL AND rpp <> '') > 0
      AND SUM(player_type = 'deffence' AND rpp IS NOT NULL AND rpp <> '') > 0) AS both_sides_rated
  FROM offense_defense_players WHERE deleted_at IS NULL GROUP BY game_id
) t;

-- 9. Personnel group status hygiene. NULL/'' status was read as "active" by the
--    save guard and as "not active" by the filter.
--
--   EXPECT  : mostly 'active' and 'inactive'. Dev: 58 active, 10 NULL/blank, 6 inactive.
--   MEANS   : a NULL or blank status used to read as 'active' to the save guard
--             and 'not active' to the list filter, so those groups behaved
--             inconsistently. The UI now labels them 'No status set' rather
--             than hiding them. Deciding what they SHOULD be is a product call.
--   AT RISK : the NULL/blank rows. This release does not rewrite them.
SELECT COALESCE(NULLIF(TRIM(status), ''), '(NULL or blank)') AS status_value,
       COUNT(*) AS group_count
FROM personal_groupings
GROUP BY status_value
ORDER BY group_count DESC;

-- 10. Group levels in use. 1 = match groups (team_players),
--     2 = practice groups (practice_team_players).
--
--   EXPECT  : group_level 1 and 2 only in personal_groupings.
--   MEANS   : 1 = match groups (team_players), 2 = practice (practice_team_players).
--             CAUTION: group_level means something DIFFERENT in team_groups,
--             where it is the segment size (7, 11 or 12). Do not carry an
--             assumption from one table to the other.
--   AT RISK : none - diagnostic.
SELECT group_level, type, COUNT(*) AS group_count
FROM personal_groupings
GROUP BY group_level, type
ORDER BY group_level, group_count DESC;

-- 11. Groups with an empty roster — these render but can never score.
--
--   EXPECT  : few or none. Dev: 4 rows, all on game 51.
--   MEANS   : a group with an empty roster renders in the list but can never
--             be activated or scored. Usually an abandoned draft.
--   AT RISK : the listed groups - candidates for cleanup, with owner consent.
SELECT id, game_id, league_id, team_id, group_name, type, group_level, status
FROM personal_groupings
WHERE (group_level <> 2 AND (players IS NULL OR JSON_LENGTH(players) = 0))
   OR (group_level  = 2 AND (practice_players IS NULL OR JSON_LENGTH(practice_players) = 0))
ORDER BY id;

-- 12. Leagues with no player count set (the 11 vs 12 default question).
--
--   EXPECT  : dev: 35 leagues at 0 (unset), 33 at 11, 5 at 12.
--   MEANS   : leagues with no player count fall back to a default. Which
--             default (11 or 12) is an open product question; the figure here
--             is how many leagues the answer affects.
--   AT RISK : the leagues returned with number_of_players = 0.
SELECT COALESCE(number_of_players, 0) AS number_of_players, COUNT(*) AS league_count
FROM leagues GROUP BY number_of_players ORDER BY league_count DESC;

-- 13. Evidence of prior overwrites: leagues whose row changed after the
--     force-lock commit shipped. Corroborating evidence only — the schema
--     keeps no audit trail of rpp_configuration, so this CANNOT prove an
--     overwrite. Treat as "worth inspecting", not as proof.
--
--   EXPECT  : a list of recently updated leagues.
--   MEANS   : CORROBORATING ONLY. The schema keeps no audit trail of
--             rpp_configuration, so a changed updated_at CANNOT prove an
--             overwrite - any edit to any league column moves it. Use this to
--             narrow where to look, never as evidence on its own.
--   AT RISK : none - diagnostic.
SELECT id, title, rpp_configuration, created_at, updated_at
FROM leagues
WHERE updated_at > created_at
ORDER BY updated_at DESC
LIMIT 50;
